<?php
namespace Wpae\Telemetry;

defined('ABSPATH') || exit;

/** Visible admin notices only; the existing client owns consent and identity. */
final class Upsells
{
    private $client;
    private $pluginFile;

    public function __construct($client, $pluginFile = '')
    {
        $this->client = $client;
        $this->pluginFile = $pluginFile;
    }

    public static function boot($client, $pluginFile)
    {
        $self = new self($client, $pluginFile);
        add_action('admin_enqueue_scripts', [$self, 'enqueue']);
        add_action('wp_ajax_wpae_upsell_shown', [$self, 'receive']);
    }

    /** id => [add-on slug (empty for Pro plan upgrades), existing notice selector]. */
    public static function notices()
    {
        return [
            'configured_user' => ['user', ''],
            'configured_customer_user' => ['user', ''],
            'configured_woocommerce' => ['woocommerce', ''],
            'configured_acf' => ['acf', ''],
            'realtime_woocommerce' => ['woocommerce', ''],
            'realtime_user' => ['user', ''],
            'realtime_acf' => ['acf', ''],
            'select_users' => ['user', '.wpallexport-user-export-notice'],
            'select_customers' => ['user', '.wpallexport-customer-export-notice'],
            'select_products' => ['woocommerce', '.wpallexport-product-export-notice'],
            'select_orders' => ['woocommerce', '.wpallexport-order-export-notice'],
            'select_coupons' => ['woocommerce', '.wpallexport-coupon-export-notice'],
            'select_reviews' => ['woocommerce', '.wpallexport-review-export-notice'],
            'refusal_user' => ['user', ''],
            'refusal_woocommerce' => ['woocommerce', ''],
            'refusal_acf' => ['acf', ''],
            'migrate_orders' => ['woocommerce', '#migrate-orders-notice'],
            'migrate_products' => ['woocommerce', '#migrate-products-notice'],
            'google_merchant' => ['woocommerce', '.custom_xml_upgrade_notice.wpallexport-google-merchants-template'],
            'variations' => ['woocommerce', ''],
            'user_meta' => ['user', ''],
            'acf_fields' => ['acf', ''],
            'scheduling_upgrade' => ['', '#scheduling-active-sites-limit-group'],
        ];
    }

    public static function attribute($id)
    {
        return isset(self::notices()[$id]) ? ' data-wpae-upsell="' . $id . '"' : '';
    }

    /** Keep translations and existing error markup intact. The marker's parent is the notice. */
    public static function notice($id, $html)
    {
        return isset(self::notices()[$id]) ? '<span data-wpae-upsell-marker="' . $id . '"></span>' . $html : $html;
    }

    private static function screen($screen)
    {
        return is_string($screen) && preg_match('/^[a-z0-9_-]{1,80}$/D', $screen);
    }

    private function enabled()
    {
        return $this->client->isEnabled() && $this->client->endpoint() !== '';
    }

    public function enqueue()
    {
        try {
            if (!current_user_can('manage_options') || !$this->enabled()) return;
            $current = get_current_screen();
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen selection; notice submissions verify their nonce.
            $screen = isset($_GET['page']) ? (is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '') : sanitize_key($current ? $current->base : '');
            if (strpos($screen, 'pmxe-admin-') !== 0 || !self::screen($screen)) return;
            $selectors = [];
            foreach (self::notices() as $id => $notice) {
                $selectors[$id] = ($notice[1] ? $notice[1] . ', ' : '') . '[data-wpae-upsell="' . $id . '"], [data-wpae-upsell-marker="' . $id . '"]';
            }
            wp_enqueue_script('wpae-upsells', plugins_url('static/js/telemetry-upsells.js', $this->pluginFile), [], '1', true);
            wp_add_inline_script('wpae-upsells', 'window.wpaeUpsells = ' . wp_json_encode([
                'endpoint' => admin_url('admin-ajax.php'), 'action' => 'wpae_upsell_shown',
                'nonce' => wp_create_nonce('wpae_upsell_shown'), 'screen' => $screen,
                'selectors' => $selectors, 'marker' => 'data-wpae-upsell-marker',
            ]) . ';', 'before');
        } catch (\Throwable $e) {
        }
    }

    public function receive()
    {
        try {
            if (!current_user_can('manage_options')
                || !check_ajax_referer('wpae_upsell_shown', 'nonce', false) || !$this->enabled()) return;
            $screen = isset($_POST['screen']) && is_string($_POST['screen']) ? sanitize_key(wp_unslash($_POST['screen'])) : '';
            $ids = isset($_POST['notices']) && is_array($_POST['notices']) ? array_slice(array_map('sanitize_key', wp_unslash($_POST['notices'])), 0, 100) : [];
            $notices = self::notices();
            foreach ($ids as $id) {
                if (isset($notices[$id])) $this->record($id, $screen);
            }
            wp_send_json_success();
        } catch (\Throwable $e) {
        }
    }

    public function record($id, $screen)
    {
        try {
            $notices = self::notices();
            $user = (int) get_current_user_id();
            if (!$this->enabled() || !$user || !is_string($id) || !isset($notices[$id]) || !self::screen($screen)) return;
            $properties = ['notice_id' => $id];
            if ($notices[$id][0] !== '') $properties['addon'] = $notices[$id][0];
            $properties['screen'] = $screen;
            $this->client->track('upsell_shown', $properties);
        } catch (\Throwable $e) {
        }
    }
}
