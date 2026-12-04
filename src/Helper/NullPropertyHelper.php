<?php

declare(strict_types=1);

namespace App\Helper;

/**
 * `null` means that a property is not there, on every level: at the top level of an element it removes the property,
 * keys of nested objects which are `null` are dropped as well, before the value is validated and stored.
 *
 * Items of lists are not touched, as their position is part of the value.
 */
class NullPropertyHelper
{
    public static function strip(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::strip(...), $value);
        }
        $result = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $key => $item) {
            if (null === $item) {
                continue;
            }
            $result[$key] = self::strip($item);
        }

        return $result;
    }
}
