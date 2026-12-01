<?php

declare(strict_types=1);

namespace App\Helper;

/**
 * Hand written check of the GeoJSON geometries which the geo types accept (RFC 7946): `Point`, `LineString`,
 * `Polygon`, `MultiPoint`, `MultiLineString` and `MultiPolygon`. Positions are `[longitude, latitude]` or `[longitude, latitude, altitude]`, a definition decides which of
 * both. Nothing is calculated, a geometry is only checked for its structure and the range of its coordinates.
 */
class GeoJsonHelper
{
    public const string POINT = 'Point';
    public const string LINE_STRING = 'LineString';
    public const string POLYGON = 'Polygon';
    public const string MULTI_POINT = 'MultiPoint';
    public const string MULTI_LINE_STRING = 'MultiLineString';
    public const string MULTI_POLYGON = 'MultiPolygon';

    /**
     * The property types of the schemas which hold geometries, mapped to their GeoJSON type.
     */
    public const array PROPERTY_TYPES = [
        'point' => self::POINT,
        'linestring' => self::LINE_STRING,
        'polygon' => self::POLYGON,
        'multipoint' => self::MULTI_POINT,
        'multilinestring' => self::MULTI_LINE_STRING,
        'multipolygon' => self::MULTI_POLYGON,
    ];

    /**
     * @param string $geometryType one of the constants of this class
     * @param int    $dimensions   2 or 3, the number of numbers of every position
     */
    public static function isValid(mixed $value, string $geometryType, int $dimensions = 2): bool
    {
        if (!is_array($value) || array_is_list($value)) {
            return false;
        }
        $keys = array_keys($value);
        sort($keys);
        if (['coordinates', 'type'] !== $keys || $value['type'] !== $geometryType || !is_array($value['coordinates'])) {
            return false;
        }
        $coordinates = $value['coordinates'];

        return match ($geometryType) {
            self::POINT => self::isPosition($coordinates, $dimensions),
            self::LINE_STRING => self::isLine($coordinates, $dimensions),
            self::POLYGON => self::isPolygon($coordinates, $dimensions),
            self::MULTI_POINT => self::isLine($coordinates, $dimensions, 1),
            self::MULTI_LINE_STRING => self::isListOf($coordinates, static fn (array $line): bool => self::isLine($line, $dimensions)),
            self::MULTI_POLYGON => self::isListOf($coordinates, static fn (array $polygon): bool => self::isPolygon($polygon, $dimensions)),
            default => false,
        };
    }

    /**
     * The GeoJSON type of a geo property type, null for all other types.
     */
    public static function getGeometryType(string $propertyType): ?string
    {
        return self::PROPERTY_TYPES[$propertyType] ?? null;
    }

    public static function isGeoPropertyType(string $propertyType): bool
    {
        return array_key_exists($propertyType, self::PROPERTY_TYPES);
    }

    /**
     * @param array<array-key, mixed>                 $values
     * @param callable(array<array-key, mixed>): bool $isValid
     */
    private static function isListOf(array $values, callable $isValid): bool
    {
        if (!array_is_list($values) || [] === $values) {
            return false;
        }
        foreach ($values as $value) {
            if (!is_array($value) || !$isValid($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $position
     *
     * @psalm-suppress PossiblyUndefinedArrayOffset the number of positions is checked against the dimensions, which are 2 or 3
     */
    private static function isPosition(array $position, int $dimensions): bool
    {
        if (!array_is_list($position) || count($position) !== $dimensions) {
            return false;
        }
        foreach ($position as $number) {
            if (!is_int($number) && !is_float($number)) {
                return false;
            }
            if (is_float($number) && (is_nan($number) || is_infinite($number))) {
                return false;
            }
        }

        return $position[0] >= -180 && $position[0] <= 180 && $position[1] >= -90 && $position[1] <= 90;
    }

    /**
     * @param array<array-key, mixed> $positions
     */
    private static function isLine(array $positions, int $dimensions, int $minimum = 2): bool
    {
        if (!array_is_list($positions) || count($positions) < $minimum) {
            return false;
        }
        foreach ($positions as $position) {
            if (!is_array($position) || !self::isPosition($position, $dimensions)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $rings the first ring is the outer ring, all others are holes
     */
    private static function isPolygon(array $rings, int $dimensions): bool
    {
        if (!array_is_list($rings) || [] === $rings) {
            return false;
        }
        foreach ($rings as $ring) {
            // a ring has at least 4 positions, the last one closes it
            if (!is_array($ring) || !self::isLine($ring, $dimensions, 4) || $ring[0] !== $ring[count($ring) - 1]) {
                return false;
            }
        }

        return true;
    }
}
