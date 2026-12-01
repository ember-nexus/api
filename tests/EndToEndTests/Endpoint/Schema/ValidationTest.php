<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use stdClass;

class ValidationTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $type, array $data, ?string $token = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->runPostRequest('/', $token ?? $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => $data]);
    }

    private function definedType(string $mode = 'partial'): string
    {
        $type = $this->newLabel('Val');
        $this->assertSame(201, $this->putSchema($type, [
            'mode' => $mode,
            'properties' => [
                'title' => ['type' => 'string', 'required' => true],
                'pages' => ['type' => 'integer'],
                'tags' => ['type' => 'list', 'items' => ['type' => 'string']],
                'author' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'required' => true]]],
            ],
        ])->getStatusCode());

        return $type;
    }

    public function testValidElementsAreCreated(): void
    {
        $type = $this->definedType();

        $response = $this->create($type, ['title' => 'T', 'pages' => 3, 'tags' => ['a'], 'author' => ['name' => 'x'], 'free' => true]);

        $this->assertIsCreatedResponse($response);
    }

    public function testWrongTypesAreRejected(): void
    {
        $type = $this->definedType();

        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'pages' => 'three']), 400);
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'tags' => ['a', 1]]), 400);
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'author' => ['age' => 3]]), 400);
    }

    public function testRequiredPropertiesAreEnforced(): void
    {
        $type = $this->definedType();

        $this->assertIsProblemResponse($this->create($type, ['pages' => 1]), 400);
    }

    public function testUpdatesAreValidated(): void
    {
        $type = $this->definedType();
        $id = $this->getUuidFromLocation($this->create($type, ['title' => 'T']));
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['pages' => 4])->getStatusCode());
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['pages' => 'x']), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['title' => null]), 400);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$id, $token, ['pages' => 1]), 400);
        $this->assertSame(204, $this->runPutRequest('/'.$id, $token, ['title' => 'new'])->getStatusCode());
    }

    public function testEnumsOnlyAcceptTheirValues(): void
    {
        $type = $this->newLabel('Val');
        $definition = ['mode' => 'partial', 'properties' => [
            'status' => ['type' => 'string', 'enum' => ['draft', 'published'], 'index' => 'exact'],
            'labels' => ['type' => 'list', 'items' => ['type' => 'string', 'enum' => ['red', 'green']]],
        ]];
        $this->assertSame(201, $this->putSchema($type, $definition)->getStatusCode());
        $this->assertSame(['draft', 'published'], $this->getSchemaData($type)['properties']['status']['enum']);
        $token = $this->getAdminWithoutCapabilityToken();

        $id = $this->getUuidFromLocation($this->create($type, ['status' => 'draft', 'labels' => ['red']]));
        $this->assertIsProblemResponse($this->create($type, ['status' => 'archived']), 400);
        $this->assertIsProblemResponse($this->create($type, ['labels' => ['red', 'blue']]), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['status' => 'Draft']), 400);
        $this->assertIsProblemResponse($this->putSchema($type, ['mode' => 'partial', 'properties' => ['status' => ['type' => 'string', 'enum' => []]]]), 400);

        // removing a value only affects writes, existing values are kept
        $definition['properties']['status']['enum'] = ['published'];
        $this->assertSame(204, $this->putSchema($type, $definition)->getStatusCode());
        $this->assertSame('draft', $this->getBody($this->runGetRequest('/'.$id, $token))['data']['status']);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['labels' => ['green']])->getStatusCode());
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['status' => 'draft']), 400);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['status' => 'published'])->getStatusCode());
    }

    public function testStrictSchemasRejectUndefinedProperties(): void
    {
        $type = $this->definedType('strict');

        $this->assertIsCreatedResponse($this->create($type, ['title' => 'T']));
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'free' => 1]), 400);
    }

    public function testStrictSchemasRejectUndefinedNestedProperties(): void
    {
        $type = $this->definedType('strict');

        $response = $this->create($type, ['title' => 'T', 'author' => ['name' => 'x', 'age' => 3]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('author.age', (string) $response->getBody());
    }

    public function testPartialSchemasAcceptUndefinedNestedProperties(): void
    {
        $type = $this->definedType('partial');

        $this->assertIsCreatedResponse($this->create($type, ['title' => 'T', 'author' => ['name' => 'x', 'age' => 3]]));
    }

    public function testStrictSchemasAcceptNestedPropertiesWhichAreAllowedExplicitly(): void
    {
        $type = $this->newLabel('Val');
        $this->assertSame(201, $this->putSchema($type, [
            'mode' => 'strict',
            'properties' => [
                'meta' => ['type' => 'object', 'additionalProperties' => true],
                'closed' => ['type' => 'object'],
            ],
        ])->getStatusCode());

        $this->assertTrue($this->getSchemaData($type)['properties']['meta']['additionalProperties'], 'an explicit true is kept');
        $this->assertIsCreatedResponse($this->create($type, ['meta' => ['any' => ['thing' => 1]], 'closed' => new stdClass()]));
        $this->assertIsProblemResponse($this->create($type, ['closed' => ['x' => 1]]), 400);
    }

    public function testAutoSchemasAcceptEverything(): void
    {
        $type = $this->newLabel('Auto');
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertIsCreatedResponse($this->create($type, ['a' => 1, 'b' => ['c' => [1, 2]]]));
    }

    public function testResettingTheSchemaRemovesTheValidation(): void
    {
        $type = $this->definedType();
        $this->runDeleteRequest('/schema/'.$type, $this->getSchemaAdminToken());

        $this->assertIsCreatedResponse($this->create($type, ['pages' => 'x']));
    }

    public function testBuiltInSavedSearchQueryIsAnObject(): void
    {
        $response = $this->create('SavedSearch', ['query' => 'text']);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testAdditionalPropertiesOfObjectsAreEnforced(): void
    {
        $type = $this->newLabel('Add');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'closed' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false],
        ]]);
        $token = $this->getSchemaAdminToken();

        $this->assertSame(201, $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['labels' => ['a' => 'x'], 'closed' => ['a' => 1]]])->getStatusCode());
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['labels' => ['a' => 1]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['closed' => ['a' => 1, 'b' => 2]]]), 400);
    }

    public function testElementIdsAreValidated(): void
    {
        $type = $this->newLabel('Ref');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => ['target' => ['type' => 'elementId', 'index' => 'exact']]]);
        $token = $this->getSchemaAdminToken();

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['target' => '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr']]);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr', $this->getBody($this->runGetRequest('/'.$this->getUuidFromLocation($response), $token))['data']['target']);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['target' => 'nope']]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['target' => 5]]), 400);
    }

    public function testGeoValuesAreValidatedAndReturnedUnchanged(): void
    {
        $type = $this->newLabel('Geo');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'where' => ['type' => 'point'],
            'high' => ['type' => 'point', 'dimensions' => 3],
            'route' => ['type' => 'linestring'],
            'area' => ['type' => 'polygon'],
        ]]);
        $token = $this->getSchemaAdminToken();
        $data = [
            'where' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]],
            'high' => ['type' => 'Point', 'coordinates' => [13.4, 52.5, 34.5]],
            'route' => ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1], [2, 1]]],
            'area' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 0]]]],
        ];

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => $data]);
        $this->assertSame(201, $response->getStatusCode());
        $stored = $this->getBody($this->runGetRequest('/'.$this->getUuidFromLocation($response), $token))['data'];
        foreach ($data as $name => $value) {
            $this->assertEquals($value, $stored[$name], $name);
        }
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['where' => 'POINT 1 2']]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['where' => ['type' => 'Point', 'coordinates' => [200, 0]]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['high' => ['type' => 'Point', 'coordinates' => [1, 2]]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['route' => ['type' => 'LineString', 'coordinates' => [[0, 0]]]]]), 400);
    }

    public function testWktIsAcceptedAndReturnedInThePreferredFormat(): void
    {
        $type = $this->newLabel('Wkt');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'plain' => ['type' => 'point'],
            'text' => ['type' => 'point'],
            'high' => ['type' => 'point', 'dimensions' => 3],
            'route' => ['type' => 'linestring'],
            'area' => ['type' => 'polygon'],
        ]]);
        $token = $this->getSchemaAdminToken();

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => [
            'plain' => 'POINT (13.4 52.5)',
            'text' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]],
            'high' => 'POINT Z (13.4 52.5 34.5)',
            'route' => 'LINESTRING (0 0, 1 1)',
            'area' => 'POLYGON ((0 0, 10 0, 10 10, 0 0), (1 1, 2 1, 2 2, 1 1))',
        ]]);

        $this->assertSame(201, $response->getStatusCode());
        $id = $this->getUuidFromLocation($response);
        $stored = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertEquals(['type' => 'Point', 'coordinates' => [13.4, 52.5]], $stored['plain'], 'GeoJSON is the default format');
        $this->assertEquals(['type' => 'Point', 'coordinates' => [13.4, 52.5]], $stored['text']);
        $stored = $this->getBody($this->runGetRequest('/'.$id, $token, ['Prefer' => 'geometry=wkt']))['data'];
        $this->assertSame('POINT (13.4 52.5)', $stored['plain']);
        $this->assertSame('POINT (13.4 52.5)', $stored['text']);
        $this->assertSame('POINT Z (13.4 52.5 34.5)', $stored['high']);
        $this->assertSame('LINESTRING (0 0, 1 1)', $stored['route']);
        $this->assertSame('POLYGON ((0 0, 10 0, 10 10, 0 0), (1 1, 2 1, 2 2, 1 1))', $stored['area']);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['plain' => 'POINT (200 0)']]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['plain' => 'POINT (1)']]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['high' => 'POINT (1 2)']]), 400);
    }
}
