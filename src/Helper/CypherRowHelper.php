<?php

declare(strict_types=1);

namespace App\Helper;

use UnexpectedValueException;

class CypherRowHelper
{
    /**
     * A value of a cypher response or of the properties of a fragment, which has to be a string.
     */
    public static function requireString(mixed $value): string
    {
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Expected a string from the database, not %s.', get_debug_type($value))); // @codeCoverageIgnore
        }

        return $value;
    }
}
