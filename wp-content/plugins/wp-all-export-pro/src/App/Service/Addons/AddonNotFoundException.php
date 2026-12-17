<?php

namespace Wpae\App\Service\Addons;


class AddonNotFoundException extends \Exception
{
    public function __construct($message = '', $code = 0, $previous = null)
    {
        parent::__construct(\Wpae\Telemetry\Telemetry::links($message, 'addon_required'), $code, $previous);
    }
}


