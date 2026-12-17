<?php

namespace Wpae\App\Service\License;

use Soflyy\WpAllExportPro\Vendor\Soflyy\Updater\InstallId;

final class UpdaterInstallId
{
    /**
     * The id the updater sends on check_version, so the server files this
     * install's licence checks on the same row as its update checks.
     *
     * @return string|null
     */
    public static function get()
    {
        if (! class_exists(InstallId::class)) {
            return null;
        }

        try {
            $id = InstallId::get();
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }
}
