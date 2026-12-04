<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\GeoJsonHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(GeoJsonHelper::class)]
class GeoJsonHelperTest extends TestCase
{
    private const array RING = [[0, 0], [10, 0], [10, 10], [0, 0]];

    /**
     * @return iterable<string, array{mixed, string, int, bool}>
     */
    public static function provider(): iterable
    {
        yield 'point' => [['type' => 'Point', 'coordinates' => [13.4, 52.5]], 'Point', 2, true];
        yield 'point integers' => [['type' => 'Point', 'coordinates' => [13, 52]], 'Point', 2, true];
        yield 'point with altitude' => [['type' => 'Point', 'coordinates' => [13.4, 52.5, 34.0]], 'Point', 3, true];
        yield 'point border values' => [['type' => 'Point', 'coordinates' => [-180, 90]], 'Point', 2, true];
        yield 'point needs 3 numbers' => [['type' => 'Point', 'coordinates' => [13.4, 52.5]], 'Point', 3, false];
        yield 'point has too many numbers' => [['type' => 'Point', 'coordinates' => [13.4, 52.5, 1]], 'Point', 2, false];
        yield 'longitude too big' => [['type' => 'Point', 'coordinates' => [180.1, 0]], 'Point', 2, false];
        yield 'latitude too big' => [['type' => 'Point', 'coordinates' => [0, 90.1]], 'Point', 2, false];
        yield 'strings' => [['type' => 'Point', 'coordinates' => ['1', '2']], 'Point', 2, false];
        yield 'nan' => [['type' => 'Point', 'coordinates' => [NAN, 0.0]], 'Point', 2, false];
        yield 'wrong type' => [['type' => 'Point', 'coordinates' => [1, 2]], 'Polygon', 2, false];
        yield 'type in lowercase' => [['type' => 'point', 'coordinates' => [1, 2]], 'Point', 2, false];
        yield 'extra key' => [['type' => 'Point', 'coordinates' => [1, 2], 'bbox' => [0, 0, 1, 1]], 'Point', 2, false];
        yield 'missing coordinates' => [['type' => 'Point'], 'Point', 2, false];
        yield 'coordinates are no list' => [['type' => 'Point', 'coordinates' => ['x' => 1, 'y' => 2]], 'Point', 2, false];
        yield 'not an object' => [[1, 2], 'Point', 2, false];
        yield 'string' => ['POINT (1 2)', 'Point', 2, false];
        yield 'null' => [null, 'Point', 2, false];
        yield 'line' => [['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]], 'LineString', 2, true];
        yield 'line with 3 positions' => [['type' => 'LineString', 'coordinates' => [[0, 0, 1], [1, 1, 2]]], 'LineString', 3, true];
        yield 'line with one position' => [['type' => 'LineString', 'coordinates' => [[0, 0]]], 'LineString', 2, false];
        yield 'line with a bad position' => [['type' => 'LineString', 'coordinates' => [[0, 0], [1]]], 'LineString', 2, false];
        yield 'line with mixed dimensions' => [['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1, 1]]], 'LineString', 2, false];
        yield 'polygon' => [['type' => 'Polygon', 'coordinates' => [self::RING]], 'Polygon', 2, true];
        yield 'polygon with hole' => [['type' => 'Polygon', 'coordinates' => [self::RING, [[1, 1], [2, 1], [2, 2], [1, 1]]]], 'Polygon', 2, true];
        yield 'polygon without rings' => [['type' => 'Polygon', 'coordinates' => []], 'Polygon', 2, false];
        yield 'polygon not closed' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 10]]]], 'Polygon', 2, false];
        yield 'polygon ring too short' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [0, 0]]]], 'Polygon', 2, false];
        yield 'polygon with a flat ring' => [['type' => 'Polygon', 'coordinates' => [[0, 0]]], 'Polygon', 2, false];
        yield 'unknown geometry type' => [['type' => 'GeometryCollection', 'coordinates' => [[0, 0]]], 'GeometryCollection', 2, false];
        yield 'multipoint' => [['type' => 'MultiPoint', 'coordinates' => [[0, 0], [1, 1]]], 'MultiPoint', 2, true];
        yield 'empty multipoint' => [['type' => 'MultiPoint', 'coordinates' => []], 'MultiPoint', 2, false];
        yield 'multipoint with wrong dimensions' => [['type' => 'MultiPoint', 'coordinates' => [[0, 0]]], 'MultiPoint', 3, false];
        yield 'multilinestring' => [['type' => 'MultiLineString', 'coordinates' => [[[0, 0], [1, 1]], [[2, 2], [3, 3]]]], 'MultiLineString', 2, true];
        yield 'multilinestring with short line' => [['type' => 'MultiLineString', 'coordinates' => [[[0, 0]]]], 'MultiLineString', 2, false];
        yield 'multipolygon' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [1, 0], [1, 1], [0, 0]]]]], 'MultiPolygon', 2, true];
        yield 'multipolygon not closed' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [1, 0], [1, 1], [0, 1]]]]], 'MultiPolygon', 2, false];
        yield 'multipolygon of polygon type' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 0]]]], 'MultiPolygon', 2, false];
    }

    #[DataProvider('provider')]
    public function testIsValid(mixed $value, string $geometryType, int $dimensions, bool $expected): void
    {
        $this->assertSame($expected, GeoJsonHelper::isValid($value, $geometryType, $dimensions));
    }

    public function testGeometryTypeOfPropertyTypes(): void
    {
        $this->assertSame('Point', GeoJsonHelper::getGeometryType('point'));
        $this->assertSame('LineString', GeoJsonHelper::getGeometryType('linestring'));
        $this->assertSame('Polygon', GeoJsonHelper::getGeometryType('polygon'));
        $this->assertSame('MultiPolygon', GeoJsonHelper::getGeometryType('multipolygon'));
        $this->assertTrue(GeoJsonHelper::isGeoPropertyType('multipoint'));
        $this->assertFalse(GeoJsonHelper::isGeoPropertyType('object'));
        $this->assertNull(GeoJsonHelper::getGeometryType('line'));
        $this->assertNull(GeoJsonHelper::getGeometryType('string'));
    }
}
