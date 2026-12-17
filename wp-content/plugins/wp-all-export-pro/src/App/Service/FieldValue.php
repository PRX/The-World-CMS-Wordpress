<?php

namespace Wpae\App\Service;

class FieldValue
{
    /**
     * maybe_unserialize() for record data, which a site's users can write: no object is ever built from it.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function unserialize($value)
    {
        if (! is_serialized($value)) {
            return $value;
        }

        $result = @unserialize(trim($value), array('allowed_classes' => false));

        // A value that held an object reaches the function as the text it was exported as.
        return self::holdsObject($result) ? $value : $result;
    }

    /**
     * maybe_unserialize() for field settings, which only ever hold arrays and scalars.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function unserializeOptions($value)
    {
        return is_serialized($value) ? @unserialize(trim($value), array('allowed_classes' => false)) : $value;
    }

    private static function holdsObject($value)
    {
        if (is_object($value)) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holdsObject($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
