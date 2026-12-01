<?php

declare(strict_types=1);

namespace App\Helper;

use JsonException;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use stdClass;

/**
 * JSON knows the empty object `{}` and the empty list `[]`, PHP arrays do not: both are `[]`. Element properties keep
 * the difference by representing an empty object as an empty {@see stdClass} on every level: it is decoded from
 * requests and backups, written as empty document to MongoDB, decoded from MongoDB and Neo4j, and encoded as `{}` in
 * responses. Every other object is a plain associative array, every list a plain list.
 */
class JsonObjectHelper
{
    /**
     * Decodes JSON like `json_decode($json, true)`, but keeps empty objects as empty {@see stdClass}.
     *
     * @param int $minDepth empty objects above this depth (the root object has the depth 0) are decoded to `[]`, e.g.
     *                      the body of a request is the map of the properties of an element, and empty is fine there
     *
     * @throws JsonException
     */
    public static function decode(string $json, int $minDepth = 1): mixed
    {
        if (1 !== \Safe\preg_match('/\{\s*\}/', $json)) {
            return \Safe\json_decode($json, true);
        }

        return self::fromDecodedObjects(\Safe\json_decode($json, false), 0, $minDepth);
    }

    /**
     * @psalm-suppress MixedAssignment
     */
    private static function fromDecodedObjects(mixed $value, int $depth, int $minDepth): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if ([] === $properties) {
                return $depth >= $minDepth ? $value : [];
            }
            foreach ($properties as $key => $item) {
                $properties[$key] = self::fromDecodedObjects($item, $depth + 1, $minDepth);
            }

            return $properties;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::fromDecodedObjects($item, $depth + 1, $minDepth);
            }
        }

        return $value;
    }

    public static function isEmptyObject(mixed $value): bool
    {
        return $value instanceof stdClass && [] === get_object_vars($value);
    }

    /**
     * Converts the documents and lists of the databases into plain values: arrays, lists and empty {@see stdClass} for
     * empty documents.
     *
     * @psalm-suppress MixedAssignment
     */
    public static function fromDatabase(mixed $value): mixed
    {
        if ($value instanceof BSONArray || $value instanceof CypherList) {
            return array_values(array_map(self::fromDatabase(...), $value instanceof CypherList ? $value->toArray() : $value->getArrayCopy()));
        }
        if ($value instanceof BSONDocument || $value instanceof CypherMap) {
            $properties = $value instanceof CypherMap ? $value->toArray() : $value->getArrayCopy();

            return [] === $properties ? new stdClass() : array_map(self::fromDatabase(...), $properties);
        }
        if (is_array($value)) {
            return array_map(self::fromDatabase(...), $value);
        }

        return $value;
    }

    /**
     * Replaces empty arrays by empty objects, for the maps of definitions (schemas), which are always objects.
     *
     * @param array<array-key, mixed> $map
     *
     * @return array<array-key, mixed>|stdClass
     */
    public static function mapOrEmptyObject(array $map): array|stdClass
    {
        return [] === $map ? new stdClass() : $map;
    }
}
