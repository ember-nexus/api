<?php

declare(strict_types=1);

namespace App\Helper;

use Stringable;

/**
 * Conversions for values of unknown type, e.g. from decoded JSON or from the databases.
 */
class MixedHelper
{
    /**
     * Scalars and stringable objects are converted, everything else is an empty string.
     */
    public static function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        return '';
    }
}
