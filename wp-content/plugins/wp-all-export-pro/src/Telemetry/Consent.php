<?php

namespace Wpae\Telemetry;

defined('ABSPATH') || exit;

use Soflyy\WpAllExportPro\Vendor\Soflyy\WpaiTelemetry\Client;

final class Consent
{
    private static $client;

    public static function boot(Client $client)
    {
        self::$client = $client;
        add_action('admin_post_pmxe_telemetry', [__CLASS__, 'save']);
        add_action('admin_notices', [__CLASS__, 'notice']);
    }

    public static function notice()
    {
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen selection; the answer verifies its own nonce.
        if (self::$client && strpos($page, 'pmxe-admin-') === 0 && current_user_can('manage_options') && self::$client->shouldShowNotice()) {
            require \PMXE_Plugin::ROOT_DIR . '/views/admin/telemetry-notice.php';
        }
    }

    public static function settings()
    {
        if (self::$client && current_user_can('manage_options')) {
            $allowed = self::$client->isAllowed();
            require \PMXE_Plugin::ROOT_DIR . '/views/admin/settings/telemetry.php';
        }
    }

    public static function save()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change usage tracking.', 'wp_all_export_plugin'), '', ['response' => 403]);
        }
        check_admin_referer('pmxe-telemetry');
        if (self::$client) {
            $source = isset($_POST['source']) && $_POST['source'] === 'notice' ? 'notice' : 'settings';
            self::$client->setOptIn(isset($_POST['allowed']) && $_POST['allowed'] === '1', $source);
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=pmxe-admin-settings&tab=support'));
        exit;
    }
}
