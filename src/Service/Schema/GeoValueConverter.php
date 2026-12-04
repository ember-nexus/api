<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\GeoJsonHelper;
use App\Helper\WktHelper;
use App\Type\Schema\SchemaPropertyType;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;

/**
 * Converts the values of geo properties between the notations a client uses and the one which is stored. Clients may
 * send GeoJSON or WKT for every geo property which the schema defines, the API stores GeoJSON. Which notation a client
 * reads back is chosen per response, see {@see self::formatOutput()}; GeoJSON is the default.
 *
 * Values which are neither are left as they are, the validation of the schema rejects them. Properties which the schema
 * does not define as geo types are never converted.
 *
 * @psalm-suppress MixedArgument
 * @psalm-suppress MixedArrayAccess
 * @psalm-suppress MixedAssignment
 */
class GeoValueConverter
{
    public const string FORMAT_GEOJSON = 'geojson';
    public const string FORMAT_WKT = 'wkt';
    public const array FORMATS = [self::FORMAT_GEOJSON, self::FORMAT_WKT];

    /**
     * Turns WKT strings into GeoJSON.
     *
     * @param array<string, array<string, mixed>> $definitions the property definitions of a schema
     * @param array<string, mixed>                $values
     *
     * @return array<string, mixed>
     */
    public function normalizeInput(array $definitions, array $values): array
    {
        /** @var array<string, mixed> $converted */
        $converted = $this->convertProperties($definitions, $values, true);

        return $converted;
    }

    /**
     * Turns the stored GeoJSON into the format of the response, which the client chooses for the whole response with the
     * header `Prefer: geometry=wkt`.
     *
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, mixed>                $values
     *
     * @return array<string, mixed>
     */
    public function formatOutput(array $definitions, array $values, string $format = self::FORMAT_GEOJSON): array
    {
        if (self::FORMAT_WKT !== $format) {
            return $values;
        }

        /** @var array<string, mixed> $converted */
        $converted = $this->convertProperties($definitions, $values, false);

        return $converted;
    }

    /**
     * @param array<array-key, mixed> $definitions
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     *
     * @psalm-suppress MixedAssignment
     */
    private function convertProperties(array $definitions, array $values, bool $input): array
    {
        foreach ($values as $name => $value) {
            if (null === $value || !is_array($definitions[$name] ?? null)) {
                continue;
            }
            $values[$name] = $this->convertValue($definitions[$name], $value, $input);
        }

        return $values;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @psalm-suppress MixedAssignment
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function convertValue(array $definition, mixed $value, bool $input): mixed
    {
        if ($value instanceof BSONDocument || $value instanceof BSONArray) {
            // documents of MongoDB only convert their first level
            $value = $this->toArray($value);
        }
        $type = is_string($definition['type'] ?? null) ? $definition['type'] : '';
        if (true === SchemaPropertyType::tryFrom($type)?->isGeo()) {
            return $input ? $this->parse($value) : $this->format($definition, $value);
        }
        if ('object' === $type && is_array($value) && !array_is_list($value)) {
            $defined = is_array($definition['properties'] ?? null) ? $definition['properties'] : [];
            $additional = is_array($definition['additionalProperties'] ?? null) ? $definition['additionalProperties'] : null;
            foreach ($value as $name => $nested) {
                $nestedDefinition = is_array($defined[$name] ?? null) ? $defined[$name] : $additional;
                if (null !== $nested && null !== $nestedDefinition) {
                    $value[$name] = $this->convertValue($nestedDefinition, $nested, $input);
                }
            }

            return $value;
        }
        if ('list' === $type && is_array($value) && array_is_list($value) && is_array($definition['items'] ?? null)) {
            foreach ($value as $index => $item) {
                if (null !== $item) {
                    $value[$index] = $this->convertValue($definition['items'], $item, $input);
                }
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>|BSONDocument|BSONArray $value
     *
     * @return array<array-key, mixed>
     */
    private function toArray(array|BSONDocument|BSONArray $value): array
    {
        $array = is_array($value) ? $value : $value->getArrayCopy();
        foreach ($array as $key => $item) {
            if ($item instanceof BSONDocument || $item instanceof BSONArray || is_array($item)) {
                $array[$key] = $this->toArray($item);
            }
        }

        return $array;
    }

    private function parse(mixed $value): mixed
    {
        if (!is_string($value) || !WktHelper::looksLikeWkt($value)) {
            return $value;
        }

        return WktHelper::parse($value) ?? $value;
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private function format(array $definition, mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        // the coordinates of a geometry which MongoDB returns are still documents of MongoDB
        $value = $this->toArray($value);
        if (!is_string($value['type'] ?? null)) {
            return $value;
        }
        $geometryType = GeoJsonHelper::getGeometryType(is_string($definition['type'] ?? null) ? $definition['type'] : '');
        if (null === $geometryType || !GeoJsonHelper::isValid($value, $geometryType, is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 2)) {
            return $value;
        }

        return WktHelper::toWkt($value);
    }
}
