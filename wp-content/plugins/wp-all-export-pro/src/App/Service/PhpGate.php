<?php

namespace Wpae\App\Service;

class PhpGate
{
    const CALL_PATTERN = '/\[\s*[a-z_\\\\][a-z0-9_\\\\:]*\s*\([\s\S]*\]/i';

    private static $googleMerchantsSections = array(
        'basicInformation', 'availabilityPrice', 'productCategories', 'uniqueIdentifiers',
        'detailedInformation', 'shipping', 'advancedAttributes',
    );

    public static function isAllowed()
    {
        return (bool) apply_filters('wp_all_export_is_php_allowed', self::constantsAllow());
    }

    private static function constantsAllow()
    {
        return ! (defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT && defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS);
    }

    public static function blockedByFilter()
    {
        return self::constantsAllow();
    }

    public static function blockedCause()
    {
        if (! self::blockedByFilter()) {
            return __('because DISALLOW_FILE_EDIT and DISALLOW_FILE_MODS are both set in wp-config.php', 'wp_all_export_plugin');
        }
        return __('by code that uses the wp_all_export_is_php_allowed filter', 'wp_all_export_plugin');
    }

    /**
     * @throws \WpaePhpBlockedException
     */
    public static function requireAllowed()
    {
        if (! self::isAllowed()) {
            throw new \WpaePhpBlockedException(self::blockedMessage());
        }
    }

    public static function isCall($code)
    {
        return is_string($code) && (bool) preg_match(self::CALL_PATTERN, '[' . trim($code, '[]') . ']');
    }

    public static function optionsCallPhp($options)
    {
        if (! is_array($options)) {
            return false;
        }

        if (isset($options['export_type']) && 'advanced' === $options['export_type'] && isset($options['wp_query']) && '' !== trim((string) $options['wp_query'])) {
            return true;
        }

        if (self::filterRulesCallPhp(isset($options['filter_rules_hierarhy']) ? $options['filter_rules_hierarhy'] : '')) {
            return true;
        }

        $exportTo = isset($options['export_to']) ? $options['export_to'] : '';
        $templateType = isset($options['xml_template_type']) ? $options['xml_template_type'] : '';

        if ('xml' === $exportTo && 'XmlGoogleMerchants' === $templateType) {
            $feed = isset($options['google_merchants_post_data']) && is_array($options['google_merchants_post_data']) ? $options['google_merchants_post_data'] : array();
            foreach (self::$googleMerchantsSections as $section) {
                if (isset($feed[$section]) && self::hasPhp($feed[$section])) {
                    return true;
                }
            }
            return false;
        }

        if ('xml' === $exportTo && 'custom' === $templateType) {
            foreach (array('custom_xml_template', 'custom_xml_template_header', 'custom_xml_template_loop', 'custom_xml_template_footer') as $key) {
                if (isset($options[$key]) && self::hasPhp($options[$key])) {
                    return true;
                }
            }
            if (isset($options['custom_xml_template_options']) && is_array($options['custom_xml_template_options']) && self::fieldsCallPhp($options['custom_xml_template_options'])) {
                return true;
            }
        }

        return self::fieldsCallPhp($options);
    }

    private static function filterRulesCallPhp($rules)
    {
        $rules = is_string($rules) && '' !== $rules ? json_decode($rules, true) : $rules;
        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $rule) {
            if (is_array($rule) && isset($rule['value']) && is_string($rule['value']) && preg_match('/^\[\s*[a-z_\\\\][a-z0-9_\\\\]*\s*\(.*\)\s*\]$/is', trim($rule['value']))) {
                return true;
            }
        }

        return false;
    }

    private static function fieldsCallPhp(array $fields)
    {
        $types = isset($fields['cc_type']) && is_array($fields['cc_type']) ? $fields['cc_type'] : array();
        $codes = isset($fields['cc_code']) && is_array($fields['cc_code']) ? $fields['cc_code'] : array();

        foreach ((isset($fields['cc_php']) && is_array($fields['cc_php']) ? $fields['cc_php'] : array()) as $id => $php) {
            $code = isset($codes[$id]) ? trim((string) $codes[$id]) : '';
            if (empty($php) || '' === $code) {
                continue;
            }
            // An SQL field whose code starts with a shortcode runs do_shortcode(), not PHP.
            if (isset($types[$id]) && 'sql' === $types[$id] && 0 === strpos($code, '[')) {
                continue;
            }
            return true;
        }

        $values = isset($fields['cc_combine_multiple_fields_value']) && is_array($fields['cc_combine_multiple_fields_value']) ? $fields['cc_combine_multiple_fields_value'] : array();
        foreach ((isset($fields['cc_combine_multiple_fields']) && is_array($fields['cc_combine_multiple_fields']) ? $fields['cc_combine_multiple_fields'] : array()) as $id => $combine) {
            if (! empty($combine) && isset($values[$id]) && self::hasPhp(html_entity_decode((string) $values[$id]))) {
                return true;
            }
        }

        foreach ((isset($fields['cc_name']) && is_array($fields['cc_name']) ? $fields['cc_name'] : array()) as $id => $name) {
            if (! is_string($name) || 0 !== strpos($name, '[') || strlen($name) - 1 !== strrpos($name, ']')) {
                continue;
            }
            if (function_exists('wp_all_export_field_name_is_data') && function_exists('wp_all_export_field_name_data_names')
                && wp_all_export_field_name_is_data($name, wp_all_export_field_name_data_names($fields, $id))) {
                continue;
            }
            return true;
        }

        return false;
    }

    private static function hasPhp($value)
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasPhp($item)) {
                    return true;
                }
            }
            return false;
        }

        if (! is_string($value)) {
            return false;
        }

        return (bool) preg_match(self::CALL_PATTERN, preg_replace('/\{[^{}]*\}/s', '', $value));
    }

    public static function blockedMessage()
    {
        if (self::blockedByFilter()) {
            /* translators: %s: why PHP functions are disabled */
            return sprintf(__('This export uses PHP functions or a WP_Query, but PHP functions are disabled on this site %s. The export was stopped before any records were exported. Remove that code from the export, or change the code that disables PHP functions.', 'wp_all_export_plugin'), self::blockedCause());
        }
        /* translators: %s: why PHP functions are disabled, e.g. "because DISALLOW_FILE_EDIT and DISALLOW_FILE_MODS are both set in wp-config.php" */
        return sprintf(__('This export uses PHP functions or a WP_Query, but PHP functions are disabled on this site %s. The export was stopped before any records were exported. Remove that code from the export, or allow PHP functions with the wp_all_export_is_php_allowed filter.', 'wp_all_export_plugin'), self::blockedCause());
    }

    public static function blockedShortMessage()
    {
        if (self::blockedByFilter()) {
            /* translators: %s: why PHP functions are disabled */
            return sprintf(__('This export uses PHP functions or a WP_Query, but PHP functions are disabled on this site %s. Runs of this export stop with an error. Remove that code, or change the code that disables PHP functions.', 'wp_all_export_plugin'), self::blockedCause());
        }
        /* translators: %s: why PHP functions are disabled */
        return sprintf(__('This export uses PHP functions or a WP_Query, but PHP functions are disabled on this site %s. Runs of this export stop with an error. Remove that code, or allow PHP functions with the wp_all_export_is_php_allowed filter.', 'wp_all_export_plugin'), self::blockedCause());
    }

    public static function disabledMessage()
    {
        if (self::blockedByFilter()) {
            /* translators: %s: why PHP functions are disabled */
            return sprintf(__('PHP functions are disabled on this site %s. Exports that use PHP functions or a WP_Query stop with an error. To allow PHP functions, change the code that disables them.', 'wp_all_export_plugin'), self::blockedCause());
        }
        /* translators: %s: why PHP functions are disabled */
        return sprintf(__('PHP functions are disabled on this site %s. Exports that use PHP functions or a WP_Query stop with an error. To allow PHP functions, use the wp_all_export_is_php_allowed filter.', 'wp_all_export_plugin'), self::blockedCause());
    }

    public static function wpQueryDisabledMessage()
    {
        if (self::blockedByFilter()) {
            /* translators: %s: why PHP functions are disabled */
            return sprintf(__('WP_Query exports are disabled on this site %s. Choose a post type to export instead, or change the code that disables PHP functions.', 'wp_all_export_plugin'), self::blockedCause());
        }
        /* translators: %s: why PHP functions are disabled */
        return sprintf(__('WP_Query exports are disabled on this site %s. Choose a post type to export instead, or allow PHP functions with the wp_all_export_is_php_allowed filter.', 'wp_all_export_plugin'), self::blockedCause());
    }

    public static function editorDisabledMessage()
    {
        /* translators: %s: why PHP functions are disabled */
        return sprintf(__('The function editor has been disabled %s.', 'wp_all_export_plugin'), self::blockedCause());
    }

    /**
     * @return array Export ID => name for every saved export that cannot run while PHP is blocked.
     */
    public static function exportsBlocked()
    {
        if (self::isAllowed()) {
            return array();
        }

        $blocked = array();
        $exports = new \PMXE_Export_List();
        foreach ($exports->setColumns('id', 'friendly_name', 'options')->getBy(array('parent_id' => 0)) as $row) {
            if (isset($row['options']) && self::optionsCallPhp($row['options'])) {
                $blocked[(int) $row['id']] = (string) $row['friendly_name'];
            }
        }

        return $blocked;
    }

    public static function renderBlockedNotice()
    {
        $blocked = self::exportsBlocked();
        if (empty($blocked)) {
            return;
        }

        $names = array();
        foreach ($blocked as $id => $name) {
            $names[] = esc_html(sprintf('#%1$d %2$s', $id, $name));
        }

        $message = sprintf(
            /* translators: 1: why PHP functions are disabled, 2: comma-separated list of exports */
            self::blockedByFilter()
                ? __('<strong>WP All Export:</strong> PHP functions are disabled on this site %1$s. These exports use PHP functions or a WP_Query and will stop with an error instead of running: %2$s. Remove that code from them, or change the code that disables PHP functions.', 'wp_all_export_plugin')
                : __('<strong>WP All Export:</strong> PHP functions are disabled on this site %1$s. These exports use PHP functions or a WP_Query and will stop with an error instead of running: %2$s. Remove that code from them, or allow PHP functions with the wp_all_export_is_php_allowed filter.', 'wp_all_export_plugin'),
            esc_html(self::blockedCause()),
            implode(', ', $names)
        );

        // Keyed to the affected exports, so a newly affected export shows the notice again.
        \PMXE_Plugin::getInstance()->showDismissibleNotice($message, 'wpae_php_blocked_' . md5(implode(',', array_keys($blocked))));
    }
}
