<?php

// A name equal to the field's own label or value came from site data, not from an admin, so it is never evaluated.
function wp_all_export_parse_field_name($name, $data_names = array()){

    if (is_string($name) && strpos($name, "[") === 0 && strpos($name, "]") === strlen($name) - 1 && ! wp_all_export_field_name_is_data($name, $data_names)){
        \Wpae\App\Service\PhpGate::requireAllowed();
        $snippet = str_replace(array("[", "]"), "", $name);
        $name = eval("return " . $snippet . ";");
    }

    return $name;
}

function wp_all_export_field_name_data_names($exportOptions, $ID){
    $names = array();
    foreach (array('cc_label', 'cc_value') as $key) {
        if (isset($exportOptions[$key][$ID]) && is_string($exportOptions[$key][$ID])) {
            $names[] = $exportOptions[$key][$ID];
        }
    }
    return $names;
}

function wp_all_export_field_name_is_data($name, $data_names){
    $forms = function ($value) {
        $value = (string) $value;
        $decoded = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        return array($value, $decoded, urldecode($value), urldecode($decoded), stripslashes($decoded));
    };

    $name_forms = $forms($name);
    foreach ((array) $data_names as $data_name) {
        if (array_intersect($name_forms, $forms($data_name))) {
            return true;
        }
    }

    return false;
}
