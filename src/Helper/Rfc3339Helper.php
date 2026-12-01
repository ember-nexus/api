<?php

declare(strict_types=1);

namespace App\Helper;

use DateTime;

use function Safe\preg_match;

/**
 * The datetime format of the API: `Y-m-d\TH:i:s` followed by a numeric offset (`+01:00`) or `Z` for UTC, without
 * fractions of seconds (RFC 3339, in PHP `DateTime::ATOM`).
 */
class Rfc3339Helper
{
    public const string REGEX = '/^\d{1,4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D';

    public static function parse(string $value): ?DateTime
    {
        if (1 !== preg_match(self::REGEX, $value)) {
            return null;
        }
        $date = DateTime::createFromFormat(DateTime::ATOM, $value);
        if (false === $date) {
            return null;
        }
        $errors = DateTime::getLastErrors();
        if (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $date;
    }
}
