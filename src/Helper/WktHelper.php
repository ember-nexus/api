<?php

declare(strict_types=1);

namespace App\Helper;

use function Safe\preg_match;

/**
 * Hand written conversion between WKT (well known text) and the GeoJSON arrays which the geo types store. Only the
 * geometries of the geo types are known: `POINT`, `LINESTRING`, `POLYGON`, `MULTIPOINT`, `MULTILINESTRING` and
 * `MULTIPOLYGON`, with two coordinates or with three (`POINT Z (1 2 3)`). An `SRID=4326;` prefix is accepted, every other reference system is rejected. WKT numbers are
 * parsed as floats.
 *
 * Parsing does not check the coordinates, that is the job of {@see GeoJsonHelper::isValid()}.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArgument
 * @psalm-suppress MixedOperand
 */
class WktHelper
{
    private const string NUMBER = '-?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?';
    private const string TYPES = 'MULTIPOINT|MULTILINESTRING|MULTIPOLYGON|POINT|LINESTRING|POLYGON';
    private const array GEOJSON_TYPES = [
        'POINT' => GeoJsonHelper::POINT,
        'LINESTRING' => GeoJsonHelper::LINE_STRING,
        'POLYGON' => GeoJsonHelper::POLYGON,
        'MULTIPOINT' => GeoJsonHelper::MULTI_POINT,
        'MULTILINESTRING' => GeoJsonHelper::MULTI_LINE_STRING,
        'MULTIPOLYGON' => GeoJsonHelper::MULTI_POLYGON,
    ];

    /**
     * Whether the value starts like a WKT geometry, to tell WKT from other strings.
     */
    public static function looksLikeWkt(string $value): bool
    {
        return null !== self::match('/^\s*(?:SRID=\d+;\s*)?(?:'.self::TYPES.')\s*Z?\s*\(/i', $value);
    }

    /**
     * @return array{type: string, coordinates: array<array-key, mixed>}|null the GeoJSON geometry, null if the text is not valid WKT
     */
    public static function parse(string $wkt): ?array
    {
        $matches = self::match('/^\s*(?:SRID=(\d+);\s*)?('.self::TYPES.')\s*(Z)?\s*(\(.*\))\s*$/is', $wkt);
        if (null === $matches) {
            return null;
        }
        if ('' !== $matches[1] && '4326' !== $matches[1]) {
            return null;
        }
        $dimensions = '' !== $matches[3] ? 3 : null;
        $type = strtoupper($matches[2]);
        $coordinates = match ($type) {
            'POINT' => self::parsePoint($matches[4], $dimensions),
            'LINESTRING' => self::parseLine($matches[4], $dimensions),
            'POLYGON' => self::parsePolygon($matches[4], $dimensions),
            // the positions of a multipoint can be written with or without parentheses, `MULTIPOINT ((1 2), (3 4))` and `MULTIPOINT (1 2, 3 4)`
            'MULTIPOINT' => self::parseGroups($matches[4], static fn (string $part): ?array => str_starts_with($part, '(') ? self::parsePoint($part, $dimensions) : self::parsePosition($part, $dimensions)),
            'MULTILINESTRING' => self::parseGroups($matches[4], static fn (string $part): ?array => self::parseLine($part, $dimensions)),
            default => self::parseGroups($matches[4], static fn (string $part): ?array => self::parsePolygon($part, $dimensions)),
        };
        if (null === $coordinates) {
            return null;
        }

        return ['type' => self::GEOJSON_TYPES[$type], 'coordinates' => $coordinates];
    }

    /**
     * @param array<array-key, mixed> $geometry a valid GeoJSON geometry
     */
    public static function toWkt(array $geometry): string
    {
        $type = array_search($geometry['type'] ?? null, self::GEOJSON_TYPES, true);
        $coordinates = is_array($geometry['coordinates'] ?? null) ? $geometry['coordinates'] : [];
        // the positions of a multipoint are written in parentheses each, `MULTIPOINT ((1 2), (3 4))`
        $depth = match ($type) {
            'POINT' => 0,
            'LINESTRING' => 1,
            'POLYGON', 'MULTILINESTRING', 'MULTIPOINT' => 2,
            default => 3,
        };
        if ('MULTIPOINT' === $type) {
            $coordinates = array_map(static fn (mixed $position): array => [$position], $coordinates);
        }

        return sprintf('%s%s %s', is_string($type) ? $type : 'MULTIPOLYGON', self::hasAltitude($coordinates) ? ' Z' : '', self::format($coordinates, $depth));
    }

    /**
     * Whether the first position of the coordinates has an altitude.
     */
    private static function hasAltitude(mixed $coordinates): bool
    {
        while (is_array($coordinates) && is_array($coordinates[0] ?? null)) {
            $coordinates = $coordinates[0];
        }

        return is_array($coordinates) && 3 === count($coordinates);
    }

    /**
     * @param array<array-key, mixed> $coordinates
     * @param int                     $depth       the number of lists around the positions, 0 for a single position
     */
    private static function format(array $coordinates, int $depth): string
    {
        if (0 === $depth) {
            return '('.self::formatPosition($coordinates).')';
        }
        if (1 === $depth) {
            return '('.implode(', ', array_map(static fn (mixed $position): string => self::formatPosition(is_array($position) ? $position : []), $coordinates)).')';
        }

        return '('.implode(', ', array_map(static fn (mixed $part): string => self::format(is_array($part) ? $part : [], $depth - 1), $coordinates)).')';
    }

    /**
     * @param array<array-key, mixed> $position
     */
    private static function formatPosition(array $position): string
    {
        return implode(' ', array_map(static fn (mixed $number): string => is_int($number) || is_float($number) ? (string) $number : '0', $position));
    }

    /**
     * @return list<float>|null
     */
    private static function parsePosition(string $text, ?int $dimensions): ?array
    {
        $matches = self::match('/^\s*('.self::NUMBER.')\s+('.self::NUMBER.')(?:\s+('.self::NUMBER.'))?\s*$/', $text);
        if (null === $matches) {
            return null;
        }
        $position = [(float) $matches[1], (float) $matches[2]];
        if ('' !== $matches[3]) {
            $position[] = (float) $matches[3];
        }
        if (null !== $dimensions && count($position) !== $dimensions) {
            return null;
        }

        return $position;
    }

    /**
     * @return list<float>|null
     */
    private static function parsePoint(string $group, ?int $dimensions): ?array
    {
        $parts = self::splitGroup($group);

        return null === $parts || 1 !== count($parts) ? null : self::parsePosition($parts[0], $dimensions);
    }

    /**
     * @return list<list<float>>|null
     */
    private static function parseLine(string $group, ?int $dimensions): ?array
    {
        return self::parseGroups($group, static fn (string $part): ?array => self::parsePosition($part, $dimensions));
    }

    /**
     * @return list<list<list<float>>>|null
     */
    private static function parsePolygon(string $group, ?int $dimensions): ?array
    {
        return self::parseGroups($group, static fn (string $part): ?array => self::parseLine($part, $dimensions));
    }

    /**
     * Parses every part of a group with the callback.
     *
     * @template T of array<array-key, mixed>
     *
     * @param callable(string): (T|null) $parse
     *
     * @return list<T>|null
     */
    private static function parseGroups(string $group, callable $parse): ?array
    {
        $parts = self::splitGroup($group);
        if (null === $parts) {
            return null;
        }
        $values = [];
        foreach ($parts as $part) {
            $value = $parse($part);
            if (null === $value) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }

    /**
     * Splits `(a, (b, c), d)` into `a`, `(b, c)` and `d`.
     *
     * @return non-empty-list<string>|null null if the text is not one group of parentheses
     */
    private static function splitGroup(string $group): ?array
    {
        $group = trim($group);
        if (!str_starts_with($group, '(') || !str_ends_with($group, ')')) {
            return null;
        }
        $parts = [];
        $current = '';
        $depth = 0;
        $length = strlen($group);
        for ($i = 1; $i < $length - 1; ++$i) {
            $character = $group[$i];
            if ('(' === $character) {
                ++$depth;
            } elseif (')' === $character) {
                --$depth;
                if ($depth < 0) {
                    return null;
                }
            } elseif (',' === $character && 0 === $depth) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        if (0 !== $depth) {
            return null;
        }
        $parts[] = trim($current);
        foreach ($parts as $part) {
            if ('' === $part) {
                return null;
            }
        }

        return $parts;
    }

    /**
     * @return array<int, string>|null the groups of the match, unmatched optional groups are empty strings
     */
    private static function match(string $pattern, string $subject): ?array
    {
        $result = preg_match($pattern, $subject, $matches);
        if (1 !== $result) {
            return null;
        }

        /** @var array<int, string> $matches */
        return $matches + array_fill(0, 5, '');
    }
}
