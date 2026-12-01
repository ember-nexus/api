<?php

declare(strict_types=1);

namespace App\Helper;

use function Safe\json_encode;
use function Safe\preg_replace;

/**
 * Builds the names of the indices which schemas create, `ens_<type>_<property>_<intent>_<hash>`.
 *
 * Type and property are lowercased, every character outside of `[a-z0-9_]` becomes `_` and each is cut to
 * {@see self::MAX_SLUG_LENGTH} characters, so the names are readable, short and valid in every database. This loses
 * information (`a-b` and `a_b`, or very long names, share a slug), therefore the hash covers the exact kind, type,
 * property path, intent and options: names never collide, and a changed option renames the index.
 */
final class SchemaIndexNameHelper
{
    public const string PREFIX = 'ens_';
    public const int MAX_SLUG_LENGTH = 32;

    /**
     * @param string                       $kind     distinguishes the indices of the databases and their kinds, e.g. `neo4j-property`
     * @param string                       $property the path of the property, or the name of a raw index
     * @param array<array-key, mixed>|null $options  options which belong to the index, null or empty if there are none
     */
    public static function build(string $kind, string $type, string $property, string $intent, ?array $options = null): string
    {
        $parts = [self::PREFIX.self::slug($type)];
        if ('' !== $property) {
            $parts[] = self::slug($property);
        }
        $parts[] = self::slug($intent);
        $parts[] = self::hash($kind, $type, $property, $intent, $options);

        return implode('_', $parts);
    }

    public static function slug(string $value): string
    {
        /** @var string $slug */
        $slug = preg_replace('/[^a-z0-9_]/', '_', strtolower($value));

        return substr($slug, 0, self::MAX_SLUG_LENGTH);
    }

    /**
     * @param array<array-key, mixed>|null $options
     *
     * @psalm-suppress MixedAssignment
     */
    private static function hash(string $kind, string $type, string $property, string $intent, ?array $options): string
    {
        $data = [$kind, $type, $property, $intent];
        if (null !== $options && [] !== $options) {
            $data[] = self::sortKeys($options);
        }

        return self::shortHash($data);
    }

    /**
     * The hash part of index names, 8 hexadecimal characters of xxh3 over the JSON of the data; also used for the id
     * indices, see {@see \App\Service\Index\IndexNameService}.
     *
     * @param list<mixed> $data
     */
    public static function shortHash(array $data): string
    {
        return substr(hash('xxh3', json_encode($data)), 0, 8);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }

        return $value;
    }
}
