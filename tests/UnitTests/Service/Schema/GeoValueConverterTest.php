<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\GeoValueConverter;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(GeoValueConverter::class)]
class GeoValueConverterTest extends TestCase
{
    private const array POINT = ['type' => 'Point', 'coordinates' => [13.4, 52.5]];

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            'where' => ['type' => 'point', 'dimensions' => 2],
            'name' => ['type' => 'string'],
            'meta' => ['type' => 'object', 'properties' => ['spot' => ['type' => 'point']], 'additionalProperties' => ['type' => 'point']],
            'spots' => ['type' => 'list', 'items' => ['type' => 'point']],
            'areas' => ['type' => 'multipolygon'],
        ];
    }

    public function testWktInputIsConvertedEverywhere(): void
    {
        $result = (new GeoValueConverter())->normalizeInput($this->definitions(), [
            'where' => 'POINT (13.4 52.5)',
            'name' => 'POINT (1 2)',
            'meta' => ['spot' => 'POINT (13.4 52.5)', 'other' => 'POINT (13.4 52.5)', 'undefined' => 'POINT (1 2)'],
            'spots' => ['POINT (13.4 52.5)', null, self::POINT],
        ]);

        $this->assertSame(self::POINT, $result['where']);
        $this->assertSame('POINT (1 2)', $result['name'], 'strings of other types are not touched');
        $this->assertSame(self::POINT, $result['meta']['spot']);
        $this->assertSame(self::POINT, $result['meta']['other']);
        $this->assertSame(self::POINT, $result['spots'][0]);
        $this->assertNull($result['spots'][1]);
        $this->assertSame(self::POINT, $result['spots'][2]);
    }

    public function testInvalidTextAndUndefinedPropertiesAreLeftAlone(): void
    {
        $result = (new GeoValueConverter())->normalizeInput($this->definitions(), ['where' => 'POINT (broken', 'unknown' => 'POINT (1 2)', 'meta' => 'POINT (1 2)']);

        $this->assertSame(['where' => 'POINT (broken', 'unknown' => 'POINT (1 2)', 'meta' => 'POINT (1 2)'], $result);
    }

    public function testOutputIsOnlyWktIfTheResponseAsksForIt(): void
    {
        $values = ['where' => self::POINT, 'meta' => ['spot' => self::POINT, 'other' => self::POINT], 'spots' => [self::POINT]];
        $converter = new GeoValueConverter();

        $this->assertSame($values, $converter->formatOutput($this->definitions(), $values));
        $this->assertSame($values, $converter->formatOutput($this->definitions(), $values, GeoValueConverter::FORMAT_GEOJSON));
        $wkt = $converter->formatOutput($this->definitions(), $values, GeoValueConverter::FORMAT_WKT);
        $this->assertSame('POINT (13.4 52.5)', $wkt['where']);
        $this->assertSame('POINT (13.4 52.5)', $wkt['meta']['spot']);
        $this->assertSame('POINT (13.4 52.5)', $wkt['meta']['other']);
        $this->assertSame(['POINT (13.4 52.5)'], $wkt['spots']);
    }

    public function testBrokenStoredValuesAreReturnedAsTheyAre(): void
    {
        $values = ['where' => ['type' => 'Point', 'coordinates' => [500, 0]], 'name' => 'x'];

        $this->assertSame($values, (new GeoValueConverter())->formatOutput($this->definitions(), $values, GeoValueConverter::FORMAT_WKT));
    }

    public function testCoordinatesFromMongoDbAreConverted(): void
    {
        $values = ['where' => ['type' => 'Point', 'coordinates' => new BSONArray([13.4, 52.5])], 'meta' => new BSONDocument(['spot' => new BSONDocument(['type' => 'Point', 'coordinates' => new BSONArray([13.4, 52.5])])])];

        $result = (new GeoValueConverter())->formatOutput($this->definitions(), $values, GeoValueConverter::FORMAT_WKT);

        $this->assertSame('POINT (13.4 52.5)', $result['where']);
        $this->assertSame('POINT (13.4 52.5)', $result['meta']['spot']);
    }

    public function testMultiGeometriesAreConvertedBothWays(): void
    {
        $areas = ['type' => 'MultiPolygon', 'coordinates' => [[[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]], [[[5.0, 5.0], [6.0, 5.0], [6.0, 6.0], [5.0, 5.0]]]]];
        $converter = new GeoValueConverter();

        $this->assertSame($areas, $converter->normalizeInput($this->definitions(), ['areas' => 'MULTIPOLYGON (((0 0, 1 0, 1 1, 0 0)), ((5 5, 6 5, 6 6, 5 5)))'])['areas']);
        $this->assertSame('MULTIPOLYGON (((0 0, 1 0, 1 1, 0 0)), ((5 5, 6 5, 6 6, 5 5)))', $converter->formatOutput($this->definitions(), ['areas' => $areas], GeoValueConverter::FORMAT_WKT)['areas']);
    }
}
