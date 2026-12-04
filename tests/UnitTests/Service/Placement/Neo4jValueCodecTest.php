<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Placement;

use App\Service\Placement\Neo4jValueCodec;
use DateTime;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\WGS843DPoint;
use Laudis\Neo4j\Types\WGS84Point;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Neo4jValueCodec::class)]
class Neo4jValueCodecTest extends TestCase
{
    public function testPointsAreNativePoints(): void
    {
        $codec = new Neo4jValueCodec();

        $point = $codec->encode(['type' => 'point'], ['type' => 'Point', 'coordinates' => [13.4, 52.5]]);
        $high = $codec->encode(['type' => 'point', 'dimensions' => 3], ['type' => 'Point', 'coordinates' => [13.4, 52.5, 30]]);

        $this->assertInstanceOf(WGS84Point::class, $point);
        $this->assertSame(13.4, $point->getLongitude());
        $this->assertSame(52.5, $point->getLatitude());
        $this->assertInstanceOf(WGS843DPoint::class, $high);
        $this->assertSame(30.0, $high->getHeight());
        $this->assertSame(['type' => 'Point', 'coordinates' => [13.4, 52.5]], $codec->decode(['type' => 'point'], $point));
        $this->assertSame(['type' => 'Point', 'coordinates' => [13.4, 52.5, 30.0]], $codec->decode(['type' => 'point'], $high));
    }

    public function testOnlyPointsAreStoredInNeo4j(): void
    {
        $codec = new Neo4jValueCodec();
        $line = ['type' => 'LineString', 'coordinates' => [[0.5, 0.5], [1.5, 1.5]]];
        $polygon = ['type' => 'Polygon', 'coordinates' => [[[0.5, 0.5], [3.5, 0.5], [3.5, 3.5], [0.5, 0.5]]]];

        $this->assertNull($codec->encode(['type' => 'linestring'], $line));
        $this->assertNull($codec->encode(['type' => 'polygon'], $polygon));
        $this->assertNull($codec->encode(['type' => 'multipoint'], ['type' => 'MultiPoint', 'coordinates' => [[1, 2]]]));
        $this->assertSame('LINESTRING (0.5 0.5, 1.5 1.5)', $codec->decode(['type' => 'linestring'], 'LINESTRING (0.5 0.5, 1.5 1.5)'), 'strings are not interpreted');
    }

    public function testInvalidGeometriesAndDocumentsCanNotBeStored(): void
    {
        $codec = new Neo4jValueCodec();

        $this->assertNull($codec->encode(['type' => 'point'], ['type' => 'Point', 'coordinates' => [500, 0]]));
        $this->assertNull($codec->encode(['type' => 'point', 'dimensions' => 3], ['type' => 'Point', 'coordinates' => [1, 2]]));
        $this->assertNull($codec->encode(['type' => 'polygon'], 'text'));
        $this->assertNull($codec->encode(['type' => 'object'], ['a' => 1]));
        $this->assertNull($codec->encode(null, ['a']));
        $this->assertNull($codec->encode(['type' => 'vector'], ['a' => 1]));
    }

    public function testScalarsVectorsAndDatesAreStoredAsTheyAre(): void
    {
        $codec = new Neo4jValueCodec();
        $date = new DateTime();

        $this->assertSame(5, $codec->encode(['type' => 'integer'], 5));
        $this->assertSame('x', $codec->encode(null, 'x'));
        $this->assertSame([0.5, 1.5], $codec->encode(['type' => 'vector'], [0.5, 1.5]));
        $this->assertSame($date, $codec->encode(['type' => 'datetime'], $date));
    }

    public function testListsAreReadAsArrays(): void
    {
        $codec = new Neo4jValueCodec();

        $this->assertSame([0.5, 1.5], $codec->decode(['type' => 'vector'], new CypherList([0.5, 1.5])));
        $this->assertSame(5, $codec->decode(null, 5));
        $this->assertSame('POINT (1 2)', $codec->decode(['type' => 'string'], 'POINT (1 2)'));
        $this->assertSame('LINESTRING nonsense', $codec->decode(['type' => 'linestring'], 'LINESTRING nonsense'));
    }
}
