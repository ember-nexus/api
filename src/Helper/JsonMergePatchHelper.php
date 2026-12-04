<?php

declare(strict_types=1);

namespace App\Helper;

/**
 * JSON Merge Patch (RFC 7386) for decoded JSON: objects are merged recursively, `null` removes a key, everything
 * else, including lists, replaces the value.
 *
 * Decoded JSON can't tell an empty object from an empty list. An empty array in the patch leaves an object of the
 * target as it is, use `null` to remove it.
 */
class JsonMergePatchHelper
{
    /**
     * @param array<array-key, mixed> $target
     * @param array<array-key, mixed> $patch
     *
     * @return array<array-key, mixed>
     */
    public static function apply(array $target, array $patch): array
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($patch as $key => $value) {
            if (null === $value) {
                unset($target[$key]);
                continue;
            }
            $current = $target[$key] ?? null;
            if (is_array($value) && (!array_is_list($value) || [] === $value) && is_array($current) && (!array_is_list($current) || [] === $current)) {
                $target[$key] = self::apply($current, $value);
                continue;
            }
            $target[$key] = $value;
        }

        return $target;
    }
}
