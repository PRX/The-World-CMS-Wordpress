<?php

namespace Soflyy\WpAllExportPro\Vendor\Soflyy\Updater;

/**
 * An opaque identifier for this install, derived from the database name, the
 * table prefix and a random salt kept in a site option.
 *
 * It is not the usage-telemetry install_id and never reads it.
 */
final class InstallId
{
    const OPTION = 'soflyy_updater_install_salt';

    /**
     * @return string|null Null when no salt can be kept, so the id is omitted rather than unstable.
     */
    public static function get()
    {
        $salt = self::salt();

        if (null === $salt) {
            return null;
        }

        return self::derive(
            defined('DB_NAME') ? (string) DB_NAME : '',
            isset($GLOBALS['wpdb']->base_prefix) ? (string) $GLOBALS['wpdb']->base_prefix : '',
            $salt
        );
    }

    /**
     * @param  string  $dbName
     * @param  string  $prefix
     * @param  string  $salt
     * @return string 32 lowercase hex characters.
     */
    public static function derive($dbName, $prefix, $salt)
    {
        return substr(hash_hmac('sha256', $dbName . "\0" . $prefix, $salt), 0, 32);
    }

    /**
     * @return string|null
     */
    private static function salt()
    {
        $salt = get_site_option(self::OPTION);

        if (is_string($salt) && '' !== $salt) {
            return $salt;
        }

        try {
            $fresh = bin2hex(random_bytes(32));
        } catch (\Exception $e) {
            return null;
        }

        add_site_option(self::OPTION, $fresh);

        $salt = get_site_option(self::OPTION);

        return is_string($salt) && '' !== $salt ? $salt : null;
    }
}
