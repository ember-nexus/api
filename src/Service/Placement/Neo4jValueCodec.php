<?php

declare(strict_types=1);

namespace App\Service\Placement;

use App\Helper\GeoJsonHelper;
use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use App\Type\Schema\SchemaPropertyType;
use DateTimeInterface;
use Laudis\Neo4j\Types\AbstractPoint;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Types\WGS843DPoint;
use Laudis\Neo4j\Types\WGS84Point;

/**
 * Translates the values of properties which are stored in Neo4j into its native types and back.
 *
 * - `point` is a native WGS 84 point, with two or three coordinates,
 * - `vector` is a list of numbers.
 *
 * Neo4j has no native documents, lists only of one scalar type and of the geometries only points, which is why objects,
 * lists and all other geometries are not stored in it.
 */
class Neo4jValueCodec
{
    /**
     * @param array<string, mixed>|null $definition the schema definition of the property
     *
     * @return mixed the value for Neo4j, null if Neo4j can not store the value
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function encode(?array $definition, mixed $value): mixed
    {
        $definition ??= [];
        $type = SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? ''));

        return match ($type) {
            SchemaPropertyType::POINT => $this->encodePoint($definition, $value),
            // Neo4j has no type for the other geometries
            SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => null,
            SchemaPropertyType::VECTOR => is_array($value) && array_is_list($value) ? $value : null,
            // scalars and dates, everything else is a document
            null, SchemaPropertyType::BOOLEAN, SchemaPropertyType::INTEGER, SchemaPropertyType::NUMBER, SchemaPropertyType::STRING, SchemaPropertyType::DATETIME, SchemaPropertyType::ELEMENT_ID, SchemaPropertyType::OBJECT, SchemaPropertyType::LIST => is_array($value) || (is_object($value) && !$value instanceof DateTimeInterface && !str_starts_with($value::class, 'Laudis\\')) ? null : $value,
        };
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     * @psalm-suppress PossiblyNullArrayAccess
     */
    private function encodePoint(array $definition, mixed $value): ?AbstractPoint
    {
        if (!is_array($value) || !GeoJsonHelper::isValid($value, GeoJsonHelper::POINT, is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 2)) {
            return null;
        }
        /** @var array<array-key, mixed> $coordinates */
        $coordinates = $value['coordinates'];
        $coordinates = array_map(static fn (mixed $number): float => (float) (is_int($number) || is_float($number) ? $number : 0), array_values($coordinates));

        return 3 === count($coordinates) ? new WGS843DPoint($coordinates[0], $coordinates[1], $coordinates[2]) : new WGS84Point($coordinates[0], $coordinates[1]);
    }

    /**
     * @param array<string, mixed>|null $definition
     *
     * @psalm-suppress MixedAssignment
     */
    public function decode(?array $definition, mixed $value): mixed
    {
        $definition ??= [];
        if ($value instanceof WGS843DPoint) {
            return ['type' => GeoJsonHelper::POINT, 'coordinates' => [$value->getLongitude(), $value->getLatitude(), $value->getHeight()]];
        }
        if ($value instanceof WGS84Point) {
            return ['type' => GeoJsonHelper::POINT, 'coordinates' => [$value->getLongitude(), $value->getLatitude()]];
        }
        if ($value instanceof AbstractPoint) {
            return $value;
        }
        if ($value instanceof CypherList || $value instanceof CypherMap) {
            return JsonObjectHelper::fromDatabase($value);
        }

        return $value;
    }
}
