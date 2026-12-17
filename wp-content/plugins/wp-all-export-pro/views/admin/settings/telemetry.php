<?php
if (!defined('ABSPATH')) exit;
if (\Soflyy\WpAllExportPro\Vendor\Soflyy\WpaiTelemetry\Environment::isHostedDemo()) return;
?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="settings wpae-set__form">
    <?php wp_nonce_field('pmxe-telemetry'); ?>
    <input type="hidden" name="action" value="pmxe_telemetry" />
    <div class="wpae-set-group">
        <h4 class="wpae-set-group__title"><?php esc_html_e('Usage Tracking', 'wp_all_export_plugin'); ?></h4>
    </div>
    <div class="wpae-set-row">
        <div class="wpae-set-row__label">
            <label for="pmxe-allow-usage-tracking"><?php esc_html_e('Usage data', 'wp_all_export_plugin'); ?></label>
        </div>
        <div class="wpae-set-row__field">
            <label class="wpae-set-check" for="pmxe-allow-usage-tracking">
                <input id="pmxe-allow-usage-tracking" name="allowed" type="checkbox" value="1" aria-describedby="pmxe-usage-description" <?php checked($allowed); ?> />
                <span><?php esc_html_e('Allow Usage Tracking', 'wp_all_export_plugin'); ?></span>
            </label>
            <p id="pmxe-usage-description" class="wpae-set-help"><?php esc_html_e('By allowing us to track usage data, we\'ll know which features, add-ons and export types to improve first.', 'wp_all_export_plugin'); ?> <?php esc_html_e('This setting applies to WP All Import and WP All Export.', 'wp_all_export_plugin'); ?></p>
        </div>
    </div>
    <p class="wpae-set-actions wpae-set-actions--save"><button type="submit" class="button button-primary"><?php esc_html_e('Save Settings', 'wp_all_export_plugin'); ?></button></p>
</form>
