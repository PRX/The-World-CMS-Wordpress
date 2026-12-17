<?php

namespace Wpae\Telemetry;

defined('ABSPATH') || exit;

/** Only export metadata belongs in telemetry; never copy an options array. */
final class ExportProperties
{
    public static function base($export)
    {
        $options = self::options($export);
        $format = isset($options['export_to']) ? $options['export_to'] : '';
        if ($format === 'csv' && !empty($options['export_to_sheet'])) {
            $format = $options['export_to_sheet'];
        }

        $postTypes = self::postTypes($options);
        $properties = [
            'export_id' => (int) $export->id,
            'post_type' => implode(',', $postTypes),
            'export_format' => in_array($format, ['csv', 'xml', 'xls', 'xlsx'], true) ? $format : 'unknown',
        ];
        if (in_array('product', $postTypes, true) || in_array('product_variation', $postTypes, true)) {
            $mode = empty($options['export_variations']) ? 1 : $options['export_variations'];
            $modes = [1 => 'parents_and_variations', 2 => 'variations_only', 3 => 'parents_only'];
            if (in_array($mode, [1, '1', 2, '2', 3, '3'], true)) {
                $properties['product_variations'] = $modes[$mode];
            }
        }

        return $properties + self::features($export, $options);
    }

    /** Only known wizard metadata; never forward the wizard's options array. */
    public static function wizard($export, array $options)
    {
        $row = (object) ['id' => $export->id ?? ($options['update_previous'] ?? 0), 'options' => $options];
        if (isset($export->scheduled)) {
            $row->scheduled = $export->scheduled;
        }
        $properties = self::base($row);
        return array_filter($properties, function ($value, $key) {
            return $key === 'export_id' ? $value > 0 : $value !== 'unknown';
        }, ARRAY_FILTER_USE_BOTH);
    }

    public static function completed($export, $trigger, $duration)
    {
        return self::base($export) + [
            'trigger' => $trigger,
            'records_total' => max(0, (int) ($export->exported ?? 0)),
            'duration_s' => $duration === null ? null : max(0, round($duration, 3)),
        ];
    }

    public static function inventory($exports)
    {
        $result = ['export_count' => 0, 'exports_by_post_type' => [], 'export_formats' => [], 'scheduled_export_count' => 0, 'real_time_export_count' => 0];
        foreach ($exports as $export) {
            if (!empty($export->parent_id)) {
                continue;
            }
            $result['export_count']++;
            foreach (self::postTypes(self::options($export)) as $type) {
                $result['exports_by_post_type'][$type] = ($result['exports_by_post_type'][$type] ?? 0) + 1;
            }
            $format = self::base($export)['export_format'];
            $result['export_formats'][$format] = ($result['export_formats'][$format] ?? 0) + 1;
            $options = self::options($export);
            if (!empty($options['enable_real_time_exports'])) {
                $result['real_time_export_count']++;
            }
            if (!empty($export->scheduled) || !empty($options['is_scheduled']) || !empty($options['scheduling_enable'])) {
                $result['scheduled_export_count']++;
            }
        }

        $result['exports_by_post_type'] = (object) $result['exports_by_post_type'];
        $result['export_formats'] = (object) $result['export_formats'];

        return $result;
    }

    public static function history($export)
    {
        $created = self::timestamp($export->created_at_gmt ?? '')
            ?: self::timestamp($export->created_at ?? '')
            ?: self::timestamp($export->registered_on ?? '');
        $seed = 'pmxe_exports:' . (int) $export->id;
        $events = [[
            'event' => 'export_created',
            'properties' => self::base($export) + ['created_via' => 'unknown'],
            'timestamp' => $created ?: time(),
            'seed' => $seed,
        ]];
        $last = self::completionTimestamp($export);
        // There is no run-history table. These fields describe the latest finished run only.
        if ($last && !empty($export->iteration) && empty($export->processing) && empty($export->executing)
            && empty($export->triggered) && empty($export->canceled)) {
            $events[] = [
                'event' => 'export_run_completed',
                'properties' => self::completed($export, null, null),
                'timestamp' => $last,
                'seed' => self::completionSeed($export),
            ];
        }

        return $events;
    }

    /** The completion hook persists registered_on in UTC before telemetry runs. */
    public static function completionTimestamp($export)
    {
        return self::timestamp($export->registered_on ?? '');
    }

    public static function completionSeed($export)
    {
        $timestamp = self::completionTimestamp($export);
        return $timestamp ? 'pmxe_exports:' . (int) $export->id . ':last:' . $timestamp . ':iteration:' . (int) ($export->iteration ?? 0) : null;
    }

    private static function features($export, array $options)
    {
        $props = [];
        $fields = $options;
        $customXml = ($options['export_to'] ?? '') === 'xml' && ($options['xml_template_type'] ?? '') === 'custom';
        $googleMerchant = ($options['export_to'] ?? '') === 'xml' && ($options['xml_template_type'] ?? '') === 'XmlGoogleMerchants';
        if ($customXml) {
            $fields = isset($options['custom_xml_template_options']) && is_array($options['custom_xml_template_options'])
                ? $options['custom_xml_template_options'] : [];
        }
        // Feed attributes are generated by the feed engine, not the column list.
        if (!$googleMerchant && isset($fields['ids']) && is_array($fields['ids'])) {
            $props['fields_count'] = count($fields['ids']);
        }

        $format = $options['export_to'] ?? null;
        // Google feeds retain the default bundle flag, so the feed mode wins.
        if ($googleMerchant) {
            $props['export_target'] = 'google_merchant';
        } elseif (self::flag($options['is_generate_import'] ?? null) === true) {
            $props['export_target'] = 'bundle';
        } elseif (is_string($format) && $format !== '') {
            $props['export_target'] = in_array($format, ['csv', 'xml', 'xls', 'xlsx'], true) ? 'file' : 'other';
        }
        $split = self::flag($options['split_large_exports'] ?? null);
        if ($split !== null) {
            $props['split_files'] = $split;
        }

        // 1 = Automatic Scheduling, 2 = manual cron; legacy schedules also
        // persist a period on the row or use the is_scheduled checkbox.
        $schedule = $options['scheduling_enable'] ?? null;
        $automatic = in_array($schedule, [1, '1', 2, '2', true], true);
        $legacy = self::flag($options['is_scheduled'] ?? null);
        if ($automatic || $legacy === true || !empty($export->scheduled)) {
            $props['scheduled'] = true;
        } elseif (self::flag($schedule) === false || $legacy === false || isset($export->scheduled)) {
            $props['scheduled'] = false;
        }
        if (isset($options['filter_rules_hierarhy']) && is_string($options['filter_rules_hierarhy'])) {
            $rules = $options['filter_rules_hierarhy'] === '' ? [] : json_decode($options['filter_rules_hierarhy'], true);
            if (is_array($rules) && array_values($rules) === $rules) {
                $count = 0;
                foreach ($rules as $rule) {
                    if (!is_array($rule) || !isset($rule['element'], $rule['condition'])
                        || !is_string($rule['element']) || !is_string($rule['condition'])) {
                        $count = null;
                        break;
                    }
                    ++$count;
                }
                if ($count !== null) $props['filters_count'] = $count;
            }
        }
        if (isset($options['xml_template_type']) && in_array($options['xml_template_type'], ['simple', 'custom', 'XmlGoogleMerchants'], true)
            && in_array($format, ['csv', 'xml'], true)) {
            $props['custom_xml_template'] = $customXml;
        }
        if ($googleMerchant && isset($options['google_merchants_post_data']) && is_array($options['google_merchants_post_data'])) {
            $props['uses_custom_php'] = false;
            // Only feed field sections; filteringData and other settings are not mappings.
            foreach (['basicInformation', 'availabilityPrice', 'productCategories', 'uniqueIdentifiers',
                'detailedInformation', 'shipping', 'advancedAttributes'] as $section) {
                if (self::hasPhp($options['google_merchants_post_data'][$section] ?? null)) {
                    $props['uses_custom_php'] = true;
                    break;
                }
            }
        } elseif ($customXml && isset($options['custom_xml_template']) && is_string($options['custom_xml_template'])) {
            $props['uses_custom_php'] = self::hasPhp($options['custom_xml_template']) || self::fieldPhp($fields);
        } elseif (!$customXml && !$googleMerchant && isset($fields['ids']) && is_array($fields['ids'])) {
            $props['uses_custom_php'] = self::fieldPhp($fields);
        }
        return $props;
    }

    private static function flag($value)
    {
        if (in_array($value, [1, '1', true], true)) return true;
        if (in_array($value, [0, '0', false, ''], true)) return false;
        return null;
    }


    /** Inspect only active mappings, never the shared Function Editor contents. */
    private static function fieldPhp(array $fields)
    {
        foreach ((array) ($fields['ids'] ?? []) as $index => $id) {
            if (self::flag($fields['cc_php'][$index] ?? null) === true) return true;
            if (self::flag($fields['cc_combine_multiple_fields'][$index] ?? null) === true
                && self::hasPhp($fields['cc_combine_multiple_fields_value'][$index] ?? null)) return true;
        }
        return false;
    }

    private static function hasPhp($value)
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasPhp($item)) return true;
            }
            return false;
        }
        if (!is_string($value)) return false;
        if (stripos($value, '<?php') !== false || strpos($value, '<?=') !== false) return true;
        $template = preg_replace('/\{[^{}]*\}/s', '', $value);
        return (bool) preg_match('/\[\s*[a-z_\\\\][a-z0-9_\\\\:]*\s*\([\s\S]*\]/i', $template);
    }

    private static function timestamp($value)
    {
        if (!is_string($value) || strpos($value, '0000-00-00') === 0 || $value === '') {
            return 0;
        }
        return (int) strtotime($value . ' UTC');
    }

    private static function options($export)
    {
        $options = $export->options;
        if (is_string($options)) {
            $options = @unserialize($options, ['allowed_classes' => false]);
        }
        return is_array($options) ? $options : [];
    }

    private static function postTypes(array $options)
    {
        $types = [];
        foreach ((array) ($options['cpt'] ?? []) as $type) {
            if (is_string($type) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $type)) {
                // Gravity Forms uses custom_<form id>; the form id is not a post type.
                $types[] = strpos($type, 'custom_') === 0 ? 'custom' : $type;
            }
        }
        return $types ? array_values(array_unique($types)) : ['unknown'];
    }
}
