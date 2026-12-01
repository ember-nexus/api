<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every primary database of the API holds every property type which it can store natively: a schema which places its
 * properties in one database, elements which use all of them, and the requests of the API on them. What is read has to
 * be what was written. Neo4j stores only points of the geo types.
 */
class NativeStorageTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array POINT = ['type' => 'Point', 'coordinates' => [13.4, 52.5]];
    private const array LINE = ['type' => 'LineString', 'coordinates' => [[0.5, 0.5], [1.5, 1.5], [2.5, 1.5]]];
    private const array POLYGON = ['type' => 'Polygon', 'coordinates' => [[[0.5, 0.5], [10.5, 0.5], [10.5, 10.5], [0.5, 0.5]], [[5.5, 1.5], [7.5, 1.5], [7.5, 3.5], [5.5, 1.5]]]];
    private const array MULTI_POINT = ['type' => 'MultiPoint', 'coordinates' => [[13.4, 52.5], [2.35, 48.85]]];
    private const array MULTI_LINE = ['type' => 'MultiLineString', 'coordinates' => [[[0.5, 0.5], [1.5, 1.5]], [[5.5, 5.5], [6.5, 6.5]]]];
    private const array MULTI_POLYGON = ['type' => 'MultiPolygon', 'coordinates' => [[[[0.5, 0.5], [3.5, 0.5], [3.5, 3.5], [0.5, 0.5]]], [[[5.5, 5.5], [8.5, 5.5], [8.5, 8.5], [5.5, 5.5]]]]];
    private const array GEO_TYPES_WITHOUT_POINT = ['linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon'];

    /**
     * @return array<string, array{string, bool}> the storage, and whether the type is a relation type
     */
    public static function storageProvider(): array
    {
        return [
            'graph node' => ['graph', false],
            'graph relation' => ['graph', true],
            'document node' => ['document', false],
            'document relation' => ['document', true],
        ];
    }

    /**
     * Property definitions of a type which stores everything which the storage supports in the storage, and nothing
     * in the other databases which the properties would need. Neo4j has no lists, documents and geometries other than
     * points.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function definitions(string $storage): array
    {
        $properties = [
            'integerValue' => ['type' => 'integer'],
            'floatValue' => ['type' => 'number'],
            'stringValue' => ['type' => 'string'],
            'booleanValue' => ['type' => 'boolean'],
            'vectorValue' => ['type' => 'vector', 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine', 'visibility' => 'public'],
            'pointValue' => ['type' => 'point'],
        ];
        if ('graph' !== $storage) {
            $properties['lineStringValue'] = ['type' => 'linestring'];
            $properties['polygonValue'] = ['type' => 'polygon'];
            $properties['multiPointValue'] = ['type' => 'multipoint'];
            $properties['multiLineStringValue'] = ['type' => 'multilinestring'];
            $properties['multiPolygonValue'] = ['type' => 'multipolygon'];
            $properties['listValue'] = ['type' => 'list'];
            $properties['documentValue'] = ['type' => 'object'];
        }

        return array_map(static fn (array $definition): array => [...$definition, 'storage' => $storage], $properties);
    }

    /**
     * @return array<string, mixed>
     */
    protected function values(string $storage): array
    {
        $values = [
            'integerValue' => 42,
            'floatValue' => 3.5,
            'stringValue' => 'hello world',
            'booleanValue' => true,
            'vectorValue' => [0.25, 0.5, 0.75],
            'pointValue' => self::POINT,
        ];
        if ('graph' !== $storage) {
            $values['lineStringValue'] = self::LINE;
            $values['polygonValue'] = self::POLYGON;
            $values['multiPointValue'] = self::MULTI_POINT;
            $values['multiLineStringValue'] = self::MULTI_LINE;
            $values['multiPolygonValue'] = self::MULTI_POLYGON;
            $values['listValue'] = ['alpha', 'beta', 'gamma'];
            $values['documentValue'] = ['text' => 'a', 'number' => 7, 'child' => ['flag' => true, 'items' => [1, 2, 3]]];
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function otherValues(string $storage): array
    {
        $values = [
            'integerValue' => -7,
            'floatValue' => 0.125,
            'stringValue' => 'changed',
            'booleanValue' => false,
            'vectorValue' => [1.5, 2.5, 3.5],
            'pointValue' => ['type' => 'Point', 'coordinates' => [-122.25, 37.75]],
        ];
        if ('graph' !== $storage) {
            $values['lineStringValue'] = ['type' => 'LineString', 'coordinates' => [[5.5, 5.5], [6.5, 6.5]]];
            $values['polygonValue'] = ['type' => 'Polygon', 'coordinates' => [[[0.5, 0.5], [4.5, 0.5], [4.5, 4.5], [0.5, 0.5]]]];
            $values['multiPointValue'] = ['type' => 'MultiPoint', 'coordinates' => [[1.5, 1.5]]];
            $values['multiLineStringValue'] = ['type' => 'MultiLineString', 'coordinates' => [[[1.5, 1.5], [2.5, 2.5]]]];
            $values['multiPolygonValue'] = ['type' => 'MultiPolygon', 'coordinates' => [[[[1.5, 1.5], [2.5, 1.5], [2.5, 2.5], [1.5, 1.5]]]]];
            $values['listValue'] = ['x', 'y'];
            $values['documentValue'] = ['other' => ['deep' => ['deeper' => 1]]];
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertValuesMatch(array $expected, array $actual): void
    {
        foreach ($expected as $name => $value) {
            $this->assertArrayHasKey($name, $actual, $name);
            $this->assertEquals($value, $actual[$name], $name);
        }
    }

    /**
     * @return array{string, string, string|null, string|null} the type, the id of the element, and the ids of its nodes if it is a relation
     */
    private function createNativeElement(string $storage, bool $relation): array
    {
        $token = $this->getSchemaAdminToken();
        $type = $relation ? 'REL_'.strtoupper(bin2hex(random_bytes(5))) : $this->newLabel('Native');
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => $this->definitions($storage)]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $start = $end = null;
        $body = ['type' => $type, 'data' => $this->values($storage)];
        if ($relation) {
            $start = $this->getUuidFromLocation($this->runPostRequest('/', $token, ['type' => 'Data', 'data' => []]));
            $end = $this->getUuidFromLocation($this->runPostRequest('/', $token, ['type' => 'Data', 'data' => []]));
            $body = [...$body, 'start' => $start, 'end' => $end];
        }
        $response = $this->runPostRequest('/', $token, $body);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return [$type, $this->getUuidFromLocation($response), $start, $end];
    }

    #[DataProvider('storageProvider')]
    public function testWrittenValuesAreReadBack(string $storage, bool $relation): void
    {
        [$type, $id] = $this->createNativeElement($storage, $relation);

        $response = $this->runGetRequest('/'.$id, $this->getSchemaAdminToken());

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->getBody($response);
        $this->assertSame($type, $body['type']);
        $this->assertValuesMatch($this->values($storage), $body['data']);
    }

    #[DataProvider('storageProvider')]
    public function testElementsCanBeReplacedPatchedAndDeleted(string $storage, bool $relation): void
    {
        [, $id, $start, $end] = $this->createNativeElement($storage, $relation);
        $token = $this->getSchemaAdminToken();

        $this->assertSame(204, $this->runPutRequest('/'.$id, $token, $this->otherValues($storage))->getStatusCode());
        $data = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertValuesMatch($this->otherValues($storage), $data);

        $patch = ['integerValue' => 1000, 'pointValue' => self::POINT, 'vectorValue' => [9.5, 8.5, 7.5]];
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, $patch)->getStatusCode());
        $data = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertValuesMatch([...$this->otherValues($storage), ...$patch], $data);

        $this->assertSame(204, $this->runPutRequest('/'.$id, $token, ['stringValue' => 'only this'])->getStatusCode());
        $data = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertSame('only this', $data['stringValue']);
        $this->assertArrayNotHasKey('integerValue', $data);
        $this->assertArrayNotHasKey('pointValue', $data);
        $this->assertArrayNotHasKey('documentValue', $data);

        $this->assertSame(204, $this->runDeleteRequest('/'.$id, $token)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest('/'.$id, $token)->getStatusCode());
        if ($relation) {
            $this->assertSame(200, $this->runGetRequest('/'.$start, $token)->getStatusCode());
            $this->assertSame(200, $this->runGetRequest('/'.$end, $token)->getStatusCode());
        }
    }

    #[DataProvider('storageProvider')]
    public function testValuesOfTheWrongTypeAreRejected(string $storage, bool $relation): void
    {
        [, $id] = $this->createNativeElement($storage, $relation);
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['pointValue' => 'nowhere']), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['vectorValue' => [1.5]]), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['integerValue' => 'text']), 400);
    }

    public function testWktIsStoredLikeGeoJson(): void
    {
        $token = $this->getSchemaAdminToken();
        [, $id] = $this->createNativeElement('graph', false);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['pointValue' => 'POINT (1.5 2.5)'])->getStatusCode());
        $this->assertEquals(['type' => 'Point', 'coordinates' => [1.5, 2.5]], $this->getBody($this->runGetRequest('/'.$id, $token))['data']['pointValue']);

        [, $id] = $this->createNativeElement('document', false);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, [
            'pointValue' => 'POINT (1.5 2.5)',
            'lineStringValue' => 'LINESTRING (0.5 0.5, 1.5 1.5)',
            'polygonValue' => 'POLYGON ((0.5 0.5, 3.5 0.5, 3.5 3.5, 0.5 0.5))',
            'multiPointValue' => 'MULTIPOINT ((1.5 2.5), (3.5 4.5))',
            'multiLineStringValue' => 'MULTILINESTRING ((0.5 0.5, 1.5 1.5), (2.5 2.5, 3.5 3.5))',
            'multiPolygonValue' => 'MULTIPOLYGON (((0.5 0.5, 3.5 0.5, 3.5 3.5, 0.5 0.5)), ((5.5 5.5, 8.5 5.5, 8.5 8.5, 5.5 5.5)))',
        ])->getStatusCode());

        $data = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertEquals(['type' => 'Point', 'coordinates' => [1.5, 2.5]], $data['pointValue']);
        $this->assertEquals(['type' => 'LineString', 'coordinates' => [[0.5, 0.5], [1.5, 1.5]]], $data['lineStringValue']);
        $this->assertEquals(['type' => 'Polygon', 'coordinates' => [[[0.5, 0.5], [3.5, 0.5], [3.5, 3.5], [0.5, 0.5]]]], $data['polygonValue']);
        $this->assertEquals(['type' => 'MultiPoint', 'coordinates' => [[1.5, 2.5], [3.5, 4.5]]], $data['multiPointValue']);
        $this->assertEquals(['type' => 'MultiLineString', 'coordinates' => [[[0.5, 0.5], [1.5, 1.5]], [[2.5, 2.5], [3.5, 3.5]]]], $data['multiLineStringValue']);
        $this->assertEquals(self::MULTI_POLYGON, $data['multiPolygonValue']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function geoTypeWithoutPointProvider(): array
    {
        $types = [];
        foreach (self::GEO_TYPES_WITHOUT_POINT as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    #[DataProvider('geoTypeWithoutPointProvider')]
    public function testNeo4jOnlyStoresPoints(string $geoType): void
    {
        $response = $this->putSchema($this->newLabel('NoGeo'), ['mode' => 'partial', 'properties' => ['shape' => ['type' => $geoType, 'storage' => 'graph']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('graph only stores points', $this->getBody($response)['detail']);
    }

    public function testGeometriesCanNotBePlacedInNeo4jPerRole(): void
    {
        $response = $this->putSchema($this->newLabel('NoGeo'), ['mode' => 'partial', 'placement' => ['roles' => ['geo' => 'graph']], 'properties' => ['spot' => ['type' => 'point']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('graph only stores points', $this->getBody($response)['detail']);
    }

    public function testElasticsearchIsNoStorage(): void
    {
        $response = $this->putSchema($this->newLabel('NoEs'), ['mode' => 'partial', 'properties' => ['name' => ['type' => 'string', 'storage' => 'elasticsearch']]]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testPointsOfNeo4jCanHaveAnAltitude(): void
    {
        $type = $this->newLabel('High');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => ['spot' => ['type' => 'point', 'dimensions' => 3, 'storage' => 'graph']]]);
        $token = $this->getSchemaAdminToken();

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['spot' => 'POINT Z (13.5 52.5 34.5)']]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertEquals(['type' => 'Point', 'coordinates' => [13.5, 52.5, 34.5]], $this->getBody($this->runGetRequest('/'.$this->getUuidFromLocation($response), $token))['data']['spot']);
    }

    public function testGeoLikeValuesWithoutDefinitionAreNotConverted(): void
    {
        $type = $this->newLabel('Plain');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => ['name' => ['type' => 'string']]]);
        $token = $this->getSchemaAdminToken();
        $geoJson = ['type' => 'Point', 'coordinates' => [13.5, 52.5]];

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['name' => 'POINT (1 2)', 'wkt' => 'POINT (13.5 52.5)', 'geoJson' => $geoJson]]);

        $this->assertSame(201, $response->getStatusCode());
        $data = $this->getBody($this->runGetRequest('/'.$this->getUuidFromLocation($response), $token))['data'];
        $this->assertSame('POINT (1 2)', $data['name']);
        $this->assertSame('POINT (13.5 52.5)', $data['wkt']);
        $this->assertEquals($geoJson, $data['geoJson']);
    }

    public function testElementsAreFoundInCollectionsToo(): void
    {
        [$type] = $this->createNativeElement('document', false);
        $token = $this->getSchemaAdminToken();

        $response = $this->runGetRequest('/', $token, ['type' => $type]);

        $this->assertSame(200, $response->getStatusCode());
    }
}
