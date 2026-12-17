<?php

namespace Wpae\Pro\Filtering;

/**
 * Class FilteringCPT
 * @package Wpae\Pro\Filtering
 */
class FilteringCustom extends FilteringBase
{

    public static $variationWhere;
    public static $variationJoin = array();

    private $add_on;


    public function __construct()
    {
        parent::__construct();

        $this->add_on = \GF_Export_Add_On::get_instance();
    }

    /**
     * @return bool
     */
    public function parse()
    {

        if ($this->isFilteringAllowed()) {

            $this->checkNewStuff();

            // No Filtering Rules defined
            if (empty($this->filterRules)) return FALSE;

            $this->queryWhere = ($this->isExportNewStuff() || $this->isExportModifiedStuff()) ? $this->queryWhere . " AND (" : " AND (";

            // Apply Filtering Rules
            foreach ($this->filterRules as $rule) {
                if (is_null($rule->parent_id)) {
                    $this->parse_single_rule($rule);
                }
            }

            if ($this->meta_query || $this->tax_query) {
                $this->queryWhere .= " ) GROUP BY {$this->wpdb->posts}.ID";
            } else {
                $this->queryWhere .= ")";
            }
        }

    }


    /**
     *
     */
    public function getExcludeQueryWhere($postsToExclude)
    {

        //return " AND ({$this->wpdb->posts}.ID NOT IN (" . implode(',', $postsToExclude) . "))";

    }

    public function getModifiedQueryWhere($export)
    {
        //$this->queryWhere .= " AND {$this->wpdb->posts}.post_modified_gmt > '" . $export->registered_on . "' ";
    }

    private function is_date_filter($element_label)
    {

        $gf_addon = \GF_Export_Add_On::get_instance()->add_on;

        $data_element = $gf_addon->get_data_element_by_slug($element_label);

        if(is_array($data_element)) {
            if (isset($data_element['filterable']) && $data_element['filterable'] === 'date') {
                return true;
            }
        }

        return false;

    }

    private function is_checkbox_field($gf_addon, $meta_key)
    {
        if (!is_scalar($meta_key) || !ctype_digit((string)$meta_key)) {
            return false;
        }

        if (!class_exists('GFAPI') || !method_exists($gf_addon, 'get_sub_post_type')) {
            return false;
        }

        $field = \GFAPI::get_field((int)$gf_addon->get_sub_post_type(), (int)$meta_key);

        return $field && $field->type === 'checkbox';
    }

    private function parse_checkbox_rule($rule, $gf_addon, $field_id, $alias)
    {
        $negated = array(
            'not_equals' => 'equals',
            'not_contains' => 'contains',
            'is_not_in_list' => 'is_in_list',
            'is_empty' => 'is_not_empty',
        );

        $inner = clone $rule;
        $inner->clause = '';

        $negate = isset($negated[$rule->condition]);
        $inner->condition = $negate ? $negated[$rule->condition] : $rule->condition;

        $condition = $inner->condition === 'is_not_empty'
            ? "<> ''"
            : $this->parse_condition($inner, false, $alias);

        $subquery = "SELECT 1 FROM {$gf_addon->get_meta_table()} AS $alias WHERE $alias.entry_id = {$gf_addon->get_main_table()}.id AND $alias.meta_key LIKE '{$field_id}.%' AND $alias.meta_value $condition";

        $this->queryWhere .= ($negate ? 'NOT ' : '') . "EXISTS ($subquery)";

        if (!empty($rule->clause)) {
            $this->queryWhere .= " {$rule->clause} ";
        }
    }

    /**
     * @param $rule
     * @return mixed|void
     */
    public function parse_single_rule($rule)
    {

        apply_filters('wp_all_export_single_filter_rule', $rule);

        $gf_addon = \GF_Export_Add_On::get_instance()->add_on;

        $element_label = str_replace('rt_', '', $rule->element);
        $element_label = str_replace('cf_', '', $element_label);

        $data_element = $gf_addon->get_data_element_by_slug($element_label);

        if ($this->is_date_filter($element_label)) {
            $this->parse_date_field($rule);
            $rule->value = "'{$rule->value}'";
        }

        if (strpos($rule->element, 'cf_') === 0) {

            $table_alias = 'wp_gf_entry_meta_' . uniqid();

            $meta_key = $data_element['element_meta_key'];

            if ($this->is_checkbox_field($gf_addon, $meta_key)) {
                $this->parse_checkbox_rule($rule, $gf_addon, (int)$meta_key, $table_alias);
                $this->recursion_parse_query($rule);
                return;
            }

            $joinString = " LEFT JOIN {$gf_addon->get_meta_table()} AS $table_alias ON ({$gf_addon->get_main_table()}.id = $table_alias.entry_id AND $table_alias.meta_key = '$meta_key') ";

            $whereString = "$table_alias.meta_value " . $this->parse_condition($rule, false, $table_alias) . "";

            if($rule->condition === 'is_empty') {
                $whereString .= " OR ifnull({$table_alias}.meta_value, '') = ''  ";
            }

            $this->queryJoin[] = $joinString;
            $this->queryWhere .= $whereString;

        } else if (strpos($rule->element, 'rt_') === 0) {

            $has_notes = [];
            $sql = "SELECT DISTINCT(entry_id) FROM {$gf_addon->get_related_table()} WHERE {$element_label} " . $this->parse_condition($rule);
            $results = $this->wpdb->get_results($sql);

            if ($results && is_array($results)) {
                foreach ($results as $result) {
                    $has_notes[] = $result->entry_id;
                }
            }

            if( $rule->condition === 'not_contains' && !count($has_notes) ) {
                $this->queryWhere .= ' 1 = 1 ';
            }


            if (is_array($has_notes) && !empty($has_notes)) {

                $query_string = "{$gf_addon->get_main_table()}.id IN ( " . implode(',', $has_notes) . " )";
                $this->queryWhere .= $query_string;
            } else {
                $this->queryWhere .= ' 1 = 0 ';
            }
        } else {
            $this->queryWhere .= $gf_addon->get_main_table() . "." . $rule->element . " " . $this->parse_condition($rule, true);

        }

        $this->recursion_parse_query($rule);
    }

    /**
     * @param $str
     * @param $prefix
     * @return string
     */
    private function removePrefix($str, $prefix)
    {
        if (substr($str, 0, strlen($prefix)) == $prefix) {
            $str = substr($str, strlen($prefix));
            return $str;
        }
        return $str;
    }
}
