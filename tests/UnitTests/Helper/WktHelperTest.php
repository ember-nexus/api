<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\GeoJsonHelper;
use App\Helper\WktHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WktHelper::class)]
class WktHelperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function validProvider(): iterable
    {
        yield 'point' => ['POINT (13.4 52.5)', ['type' => 'Point', 'coordinates' => [13.4, 52.5]]];
        yield 'point without space' => ['POINT(13.4 52.5)', ['type' => 'Point', 'coordinates' => [13.4, 52.5]]];
        yield 'lowercase and spaces' => ["  point  ( -13  52.5 )\n", ['type' => 'Point', 'coordinates' => [-13.0, 52.5]]];
        yield 'point z' => ['POINT Z (1 2 3)', ['type' => 'Point', 'coordinates' => [1.0, 2.0, 3.0]]];
        yield 'point with three numbers' => ['POINT (1 2 3)', ['type' => 'Point', 'coordinates' => [1.0, 2.0, 3.0]]];
        yield 'exponent' => ['POINT (1e1 2.5E-1)', ['type' => 'Point', 'coordinates' => [10.0, 0.25]]];
        yield 'srid' => ['SRID=4326;POINT (1 2)', ['type' => 'Point', 'coordinates' => [1.0, 2.0]]];
        yield 'linestring' => ['LINESTRING (0 0, 1 1, 2 1)', ['type' => 'LineString', 'coordinates' => [[0.0, 0.0], [1.0, 1.0], [2.0, 1.0]]]];
        yield 'linestring z' => ['LINESTRING Z (0 0 1, 1 1 2)', ['type' => 'LineString', 'coordinates' => [[0.0, 0.0, 1.0], [1.0, 1.0, 2.0]]]];
        yield 'polygon' => ['POLYGON ((0 0, 10 0, 10 10, 0 0))', ['type' => 'Polygon', 'coordinates' => [[[0.0, 0.0], [10.0, 0.0], [10.0, 10.0], [0.0, 0.0]]]]];
        yield 'multipoint' => ['MULTIPOINT ((1 2), (3 4))', ['type' => 'MultiPoint', 'coordinates' => [[1.0, 2.0], [3.0, 4.0]]]];
        yield 'multipoint without inner parentheses' => ['MULTIPOINT (1 2, 3 4)', ['type' => 'MultiPoint', 'coordinates' => [[1.0, 2.0], [3.0, 4.0]]]];
        yield 'multilinestring' => ['MULTILINESTRING ((0 0, 1 1), (2 2, 3 3, 4 4))', ['type' => 'MultiLineString', 'coordinates' => [[[0.0, 0.0], [1.0, 1.0]], [[2.0, 2.0], [3.0, 3.0], [4.0, 4.0]]]]];
        yield 'multipolygon z' => ['MULTIPOLYGON Z (((0 0 1, 1 0 1, 1 1 1, 0 0 1)))', ['type' => 'MultiPolygon', 'coordinates' => [[[[0.0, 0.0, 1.0], [1.0, 0.0, 1.0], [1.0, 1.0, 1.0], [0.0, 0.0, 1.0]]]]]];
        yield 'polygon with hole' => ['POLYGON ((0 0, 10 0, 10 10, 0 0), (1 1, 2 1, 2 2, 1 1))', ['type' => 'Polygon', 'coordinates' => [[[0.0, 0.0], [10.0, 0.0], [10.0, 10.0], [0.0, 0.0]], [[1.0, 1.0], [2.0, 1.0], [2.0, 2.0], [1.0, 1.0]]]]];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('validProvider')]
    public function testParse(string $wkt, array $expected): void
    {
        $this->assertSame($expected, WktHelper::parse($wkt));
        $this->assertTrue(WktHelper::looksLikeWkt($wkt));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['hello'];
        yield 'unknown geometry' => ['GEOMETRYCOLLECTION (POINT (1 2))'];
        yield 'empty multipoint' => ['MULTIPOINT ()'];
        yield 'unbalanced parentheses' => ['MULTILINESTRING ((0 0, 1 1)'];
        yield 'multipolygon with flat rings' => ['MULTIPOLYGON ((0 0, 1 0, 1 1, 0 0))'];
        yield 'empty part' => ['MULTIPOINT ((1 2), )'];
        yield 'missing parentheses' => ['POINT 1 2'];
        yield 'one number' => ['POINT (1)'];
        yield 'four numbers' => ['POINT (1 2 3 4)'];
        yield 'z with two numbers' => ['POINT Z (1 2)'];
        yield 'comma' => ['POINT (1, 2)'];
        yield 'other srid' => ['SRID=3857;POINT (1 2)'];
        yield 'linestring needs parentheses' => ['LINESTRING (0 0, 1 1'];
        yield 'bad position inside' => ['LINESTRING (0 0, a b)'];
        yield 'polygon with single parentheses' => ['POLYGON (0 0, 1 1, 1 0, 0 0)'];
        yield 'trailing text' => ['POINT (1 2) x'];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalidTextIsNotParsed(string $wkt): void
    {
        $this->assertNull(WktHelper::parse($wkt));
    }

    public function testLooksLikeWktIsFalseForOtherText(): void
    {
        $this->assertFalse(WktHelper::looksLikeWkt('Point of sale'));
        $this->assertFalse(WktHelper::looksLikeWkt('hello POINT (1 2)'));
        $this->assertTrue(WktHelper::looksLikeWkt('POINT (broken'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function writeProvider(): iterable
    {
        yield 'point' => [['type' => 'Point', 'coordinates' => [13.4, 52.5]], 'POINT (13.4 52.5)'];
        yield 'point integers' => [['type' => 'Point', 'coordinates' => [13, 52]], 'POINT (13 52)'];
        yield 'point z' => [['type' => 'Point', 'coordinates' => [1, 2, 3.5]], 'POINT Z (1 2 3.5)'];
        yield 'linestring' => [['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]], 'LINESTRING (0 0, 1 1)'];
        yield 'linestring z' => [['type' => 'LineString', 'coordinates' => [[0, 0, 1], [1, 1, 2]]], 'LINESTRING Z (0 0 1, 1 1 2)'];
        yield 'polygon' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 0]]]], 'POLYGON ((0 0, 10 0, 10 10, 0 0))'];
        yield 'multipoint' => [['type' => 'MultiPoint', 'coordinates' => [[1, 2], [3, 4]]], 'MULTIPOINT ((1 2), (3 4))'];
        yield 'multilinestring' => [['type' => 'MultiLineString', 'coordinates' => [[[0, 0], [1, 1]], [[2, 2], [3, 3]]]], 'MULTILINESTRING ((0 0, 1 1), (2 2, 3 3))'];
        yield 'multipolygon z' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0, 1], [1, 0, 1], [1, 1, 1], [0, 0, 1]]], [[[5, 5, 1], [6, 5, 1], [6, 6, 1], [5, 5, 1]]]]], 'MULTIPOLYGON Z (((0 0 1, 1 0 1, 1 1 1, 0 0 1)), ((5 5 1, 6 5 1, 6 6 1, 5 5 1)))'];
        yield 'polygon with hole' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 0]], [[1, 1], [2, 1], [2, 2], [1, 1]]]], 'POLYGON ((0 0, 10 0, 10 10, 0 0), (1 1, 2 1, 2 2, 1 1))'];
    }

    /**
     * @param array<string, mixed> $geometry
     */
    #[DataProvider('writeProvider')]
    public function testToWkt(array $geometry, string $expected): void
    {
        $this->assertSame($expected, WktHelper::toWkt($geometry));
    }

    /**
     * @param array<string, mixed> $geometry
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    #[DataProvider('writeProvider')]
    public function testWktRoundTripsToTheSameGeometry(array $geometry, string $wkt): void
    {
        $parsed = WktHelper::parse(WktHelper::toWkt($geometry));

        $this->assertNotNull($parsed);
        $this->assertEquals($geometry, $parsed);
        $this->assertTrue(GeoJsonHelper::isValid($parsed, $geometry['type'], count($this->firstPosition($geometry))));
    }

    /**
     * @param array<string, mixed> $geometry
     *
     * @return array<array-key, mixed>
     */
    private function firstPosition(array $geometry): array
    {
        $position = $geometry['coordinates'];
        while (is_array($position[0] ?? null)) {
            $position = $position[0];
        }

        return $position;
    }
}
