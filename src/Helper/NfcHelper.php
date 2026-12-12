<?php

declare(strict_types=1);

namespace App\Helper;

use App\Exception\NfcKeyCollisionException;
use Normalizer;

/**
 * Unicode normalization form C (NFC) of strings and of the strings (values and keys) within nested arrays.
 */
class NfcHelper
{
    /**
     * Strings which are not valid UTF-8 are returned unchanged.
     */
    public static function normalizeString(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $value;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     *
     * @throws NfcKeyCollisionException if two different keys of one array are equal after the normalization
     *
     * @psalm-suppress MixedAssignment
     */
    public static function normalizeArray(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $key = is_string($key) ? self::normalizeString($key) : $key;
            if (is_string($value)) {
                $value = self::normalizeString($value);
            } elseif (is_array($value)) {
                $value = self::normalizeArray($value);
            }
            if (array_key_exists($key, $result)) {
                throw new NfcKeyCollisionException(is_string($key) ? $key : (string) $key);
            }
            $result[$key] = $value;
        }

        return $result;
    }
}
