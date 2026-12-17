<?php

namespace Wpae\Telemetry;

defined('ABSPATH') || exit;

use Soflyy\WpAllExportPro\Vendor\Soflyy\WpaiTelemetry\Client;
use Soflyy\WpAllExportPro\Vendor\Soflyy\WpaiTelemetry\ErrorInfo;
use Throwable;

final class Telemetry
{
    private static $client;
    private static $current;
    private static $realTimeRecords = [];

    public static function boot($pluginFile)
    {
        try {
            self::$client = Client::boot([
                'product' => 'wpae',
                'edition' => 'pro',
                'plugin_version' => PMXE_VERSION,
                'version_options' => ['wp_all_export_pro_db_version', 'wp_all_export_db_version'],
                'license_key' => [__CLASS__, 'licenseKey'],
                'plugin_file' => $pluginFile,
            ]);
            require_once __DIR__ . '/Upsells.php';
            Upsells::boot(self::$client, $pluginFile);
            require_once __DIR__ . '/Consent.php';
            Consent::boot(self::$client);
            require_once __DIR__ . '/ErrorText.php';
            add_action('wpai_telemetry_daily_wpae', [__CLASS__, 'inventory']);
            add_action('pmxe_after_export', [__CLASS__, 'completed'], PHP_INT_MAX, 2);
            add_action('init', [__CLASS__, 'registerBackfill'], 21);
            add_filter('wp_php_error_message', [__CLASS__, 'fatalErrorMessage'], 1, 2);
            register_shutdown_function([__CLASS__, 'shutdown']);
        } catch (Throwable $e) {
            self::$client = null;
        }
    }

    public static function licenseKey()
    {
        try {
            return trim((string) \PMXE_Plugin::getLicenseKey());
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function enabled()
    {
        return self::$client && self::$client->isEnabled() && Client::endpoint() !== '';
    }

    public static function link($url, $location)
    {
        try {
            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            if (self::enabled() && in_array($host, ['wpallimport.com', 'www.wpallimport.com'], true)) {
                return self::$client->link($url, $location);
            }
        } catch (Throwable $e) {
        }
        return $url;
    }

    /** Preserve translated HTML while attributing its store links. */
    public static function links($html, $location)
    {
        try {
            return preg_replace_callback('~href=([\'\"])(https?://(?:www\.)?wpallimport\\.com(?:/[^\'\"<>]*)?)\\1~i', function ($match) use ($location) {
                $url = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
                $linked = self::link($url, $location);
                return $linked === $url ? $match[0] : 'href=' . $match[1] . esc_url($linked) . $match[1];
            }, $html);
        } catch (Throwable $e) {
            return $html;
        }
    }

    public static function wizardStep($action, $isWizard = true, $export = null, array $options = [])
    {
        try {
            if (self::enabled()) {
                Wizard::viewed(self::$client, $action, $isWizard, $export, $options);
            }
        } catch (Throwable $e) {
        }
    }

    public static function addonRequired($addon, array $options, $export = null, $trigger = 'manual')
    {
        try {
            if (self::enabled()) {
                $export = $export ?: self::$current;
                $run = $export ? get_option(self::runKey($export), []) : [];
                Wizard::refused(self::$client, $addon, $options, $export, $run['trigger'] ?? self::trigger($trigger));
                if ($export) {
                    delete_option(self::runKey($export));
                    self::unwatch();
                }
            }
        } catch (Throwable $e) {
        }
    }

    public static function created($export, $via = 'wizard')
    {
        try {
            if (self::enabled()) {
                $via = empty($export->parent_id) ? $via : 'automatic';
                self::$client->track('export_created', ExportProperties::base($export) + ['created_via' => $via], [], null, 'pmxe_exports:' . (int) $export->id);
            }
        } catch (Throwable $e) {
        }
    }

    /** Persist once at run start, so duration/trigger survive AJAX and cron requests. */
    public static function start($export, $trigger, $restart = false)
    {
        try {
            if (!self::enabled()) {
                return;
            }
            $key = self::runKey($export);
            $run = get_option($key, []);
            if ($restart || empty($run['started_at'])) {
                $run = ['started_at' => microtime(true), 'trigger' => !$restart && isset($run['trigger']) ? $run['trigger'] : self::trigger($trigger)]
                    + self::scheduleRun(!$restart && isset($run['schedule_run_id']) ? $run['schedule_run_id'] : null, $trigger);
                update_option($key, $run, false);
            }
        } catch (Throwable $e) {
        }
    }

    /** Remember the authenticated scheduler; queueing time is not export duration. */
    public static function prepare($export, $trigger)
    {
        try {
            if (self::enabled()) {
                update_option(self::runKey($export), ['trigger' => self::trigger($trigger)] + self::scheduleRun(null, $trigger), false);
            }
        } catch (Throwable $e) {
        }
    }

    /** Called by an executor on continuation too; it queues no event and writes no run state. */
    public static function watch($export)
    {
        self::$current = $export;
    }

    public static function unwatch()
    {
        self::$current = null;
    }

    /** Automatic Scheduling names each run it starts; repeating the name lets its report and ours count as one run. */
    private static function scheduleRun($known, $trigger)
    {
        $id = $known ?: strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WPAI_SCHEDULE_RUN_ID'] ?? '')));

        return self::trigger($trigger) === 'scheduling' && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id)
            ? ['schedule_run_id' => $id] : [];
    }

    public static function trigger($fallback)
    {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        if (in_array($fallback, ['cron', 'scheduling'], true)) {
            // Both callers share the cron-key endpoints. The service worker sends
            // this exact user agent (tasks/makerequest.py); never emit its value.
            return sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')) === 'WPAI Scheduler' ? 'scheduling' : 'cron';
        }
        return $fallback;
    }

    public static function completed($id, $export)
    {
        try {
            if (!self::$current || (int) self::$current->id !== (int) $id || !self::enabled()) {
                return;
            }
            $run = get_option(self::runKey($export), []);
            // Real-time exports fire pmxe_after_export per record; they have no run state.
            if (empty($run['started_at'])) {
                return;
            }
            $properties = ExportProperties::completed($export, $run['trigger'], microtime(true) - $run['started_at'])
                + array_intersect_key($run, ['schedule_run_id' => true]);
            $timestamp = ExportProperties::completionTimestamp($export);
            self::$client->track('export_run_completed', $properties, [], $timestamp ?: null, ExportProperties::completionSeed($export));
            delete_option(self::runKey($export));
            self::unwatch();
        } catch (Throwable $e) {
        }
    }

    public static function failed($export, $error)
    {
        try {
            if (!self::enabled()) {
                return;
            }
            $run = get_option(self::runKey($export), []);
            if (empty($run['started_at'])) {
                return;
            }
            $failure = ErrorInfo::from($error, dirname(__DIR__, 2), $error instanceof \ErrorException ? 'php_fatal' : 'exception');
            $failure['private']['error_raw'] = ErrorText::scrub($failure['private']['error_raw'], dirname(__DIR__, 2));
            if (!$error instanceof Throwable) {
                $failure['properties']['error_observed_at'] = $failure['properties']['error_location'];
                unset($failure['properties']['error_location']);
            }
            self::$client->track('export_run_failed', ExportProperties::base($export) + [
                'trigger' => $run['trigger'],
            ] + array_intersect_key($run, ['schedule_run_id' => true]) + $failure['properties'], $failure['private'], null, self::runSeed($export, $run));
            delete_option(self::runKey($export));
            self::unwatch();
        } catch (Throwable $e) {
        }
    }

    public static function failedCurrent($error)
    {
        if (self::$current) {
            self::failed(self::$current, $error);
        }
    }

    public static function shutdown()
    {
        self::failFatal(error_get_last());
        self::persistRealTimeRecords();
    }

    /** Queue before WordPress's fatal handler can terminate shutdown in wp_die(). */
    public static function fatalErrorMessage($message, $error)
    {
        self::failFatal($error);
        self::persistRealTimeRecords();
        return $message;
    }

    private static function failFatal($error)
    {
        if (is_array($error) && isset($error['type'], $error['message'])
            && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            self::failedCurrent(new \ErrorException($error['message'], 0, $error['type'], $error['file'] ?? '', $error['line'] ?? 0));
        }
    }

    private static function runKey($export)
    {
        return 'wpai_telemetry_run_wpae_' . (int) $export->id;
    }

    private static function runSeed($export, array $run)
    {
        return 'pmxe_exports:' . (int) $export->id . ':run:' . $run['started_at'];
    }


    public static function inventory()
    {
        try {
            if (self::enabled()) {
                $blog = get_current_blog_id();
                $counter = get_option('wpai_telemetry_realtime_wpae', []);
                $total = (($counter['install_id'] ?? '') === self::$client->installId() ? (int) ($counter['records'] ?? 0) : 0) + (self::$realTimeRecords[$blog] ?? 0);
                if (self::$client->track('inventory_reported', ExportProperties::inventory(self::exports()) + ['real_time_records_exported' => $total])) {
                    delete_option('wpai_telemetry_realtime_wpae');
                    unset(self::$realTimeRecords[$blog]);
                }
            }
        } catch (Throwable $e) {
        }
    }

    /** Accumulate batches without reading or writing the saved counter. */
    public static function realTimeRecords($records)
    {
        try {
            if (self::enabled() && $records > 0) {
                $blog = get_current_blog_id();
                self::$realTimeRecords[$blog] = (self::$realTimeRecords[$blog] ?? 0) + (int) $records;
            }
        } catch (Throwable $e) {
        }
    }

    private static function persistRealTimeRecords()
    {
        foreach (self::$realTimeRecords as $blog => $records) {
            $switched = $blog !== get_current_blog_id();
            try {
                if ($switched) {
                    switch_to_blog($blog);
                }
                if (self::enabled()) {
                    $counter = get_option('wpai_telemetry_realtime_wpae', []);
                    $install = self::$client->installId();
                    $total = ($counter['install_id'] ?? '') === $install ? (int) ($counter['records'] ?? 0) : 0;
                    update_option('wpai_telemetry_realtime_wpae', ['install_id' => $install, 'records' => $total + $records], false);
                }
                unset(self::$realTimeRecords[$blog]);
            } catch (Throwable $e) {
            } finally {
                if ($switched) {
                    try {
                        restore_current_blog();
                    } catch (Throwable $e) {
                    }
                }
            }
        }
    }

    public static function registerBackfill()
    {
        try {
            if (self::enabled()) {
                self::$client->backfillOnce('history_v1', function ($backfill) {
                    try {
                        foreach (self::exports() as $export) {
                            foreach (ExportProperties::history($export) as $event) {
                                if (!$backfill->add($event['event'], $event['properties'], $event['timestamp'], $event['seed'])) {
                                    return false;
                                }
                            }
                        }
                        return true;
                    } catch (Throwable $e) {
                        return false;
                    }
                });
            }
        } catch (Throwable $e) {
        }
    }

    private static function exports()
    {
        global $wpdb;

        $after = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin tables have no query API; fresh paged inventory/history reads must reflect current run state.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}pmxe_exports WHERE id > %d ORDER BY id LIMIT %d", $after, 100));
            if ($wpdb->last_error) {
                throw new \RuntimeException('Could not read export inventory.');
            }
            foreach ((array) $rows as $row) {
                $after = (int) $row->id;
                yield $row;
            }
        } while (count((array) $rows) === 100);
    }
}
