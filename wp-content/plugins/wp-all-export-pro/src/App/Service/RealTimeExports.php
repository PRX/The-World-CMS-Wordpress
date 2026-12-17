<?php

namespace Wpae\App\Service;

class RealTimeExports
{
    const OPTION = 'pmxe_realtime_export_ids';

    public static function ids()
    {
        $ids = get_option(self::OPTION, false);

        if (!is_array($ids)) {
            $ids = self::rebuild();
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public static function running()
    {
        $ids = self::ids();

        if (empty($ids)) {
            return array();
        }

        $list = new \PMXE_Export_List();
        $exports = array();

        foreach ($list->setColumns($list->getTable() . '.*')->getBy(array('id IN' => $ids)) as $export) {
            if (isset($export['options']) && self::isRunning($export['options'])) {
                $exports[] = $export;
            }
        }

        return $exports;
    }

    public static function isRunning($options)
    {
        return is_array($options)
            && !empty($options['enable_real_time_exports'])
            && !empty($options['enable_real_time_exports_running']);
    }

    public static function sync($export)
    {
        if (!isset($export['id']) || !isset($export['options'])) {
            return;
        }

        self::set((int) $export['id'], self::isRunning($export['options']));
    }

    public static function forget($id)
    {
        self::set((int) $id, false);
    }

    // One row at a time, so the unserialized options of every export are never held at once.
    public static function rebuild()
    {
        global $wpdb;

        $table = \PMXE_Plugin::getInstance()->getTablePrefix() . 'exports';
        $ids = array();

        foreach ((array) $wpdb->get_col("SELECT id FROM {$table}") as $id) {
            $options = maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT options FROM {$table} WHERE id = %d", $id)));

            if (self::isRunning($options)) {
                $ids[] = (int) $id;
            }
        }

        update_option(self::OPTION, $ids, true);

        return $ids;
    }

    private static function set($id, $member)
    {
        if (!$id) {
            return;
        }

        $ids = get_option(self::OPTION, false);

        if (!is_array($ids)) {
            self::rebuild();

            return;
        }

        $ids = array_map('intval', $ids);

        if (in_array($id, $ids, true) === $member) {
            return;
        }

        $ids = $member ? array_merge($ids, array($id)) : array_diff($ids, array($id));

        update_option(self::OPTION, array_values(array_unique($ids)), true);
    }
}
