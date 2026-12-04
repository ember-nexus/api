<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use App\Helper\SchemaIndexNameHelper;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\Neo4jMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use MongoDB\Client as MongoClient;
use MongoDB\Model\IndexInfo;
use PHPUnit\Framework\Attributes\Group;

/**
 * Queued migrations are run in the background by `migration:run`, which also runs the migrations of other tests.
 */
#[Group('command')]
class MigrationRunTest extends BaseCronTestCase
{
    private const string ADMIN_EMAIL = 'admin@roles.user.endpoint.localhost.dev';

    private function adminToken(): string
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::ADMIN_EMAIL,
            'password' => '1234',
            'capabilities' => ['schema.manage'],
        ]);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getBody($response)['token'];
    }

    public function testQueuedMigrationsCreateTheIndices(): void
    {
        $token = $this->adminToken();
        $type = 'Run'.bin2hex(random_bytes(5));
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['year' => ['type' => 'integer', 'index' => 'exact']]])->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($id.': succeeded', $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame('succeeded', $data['status']);
        $this->assertSame('succeeded', $data['_steps'][0]['status']);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);
        $this->assertSame(204, $this->runPostRequest('/migration', $token, ['schemaName' => $type])->getStatusCode());

        $this->putSchemaWithoutProperties($type, $token);
        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        $this->assertSame('drop-index', $plan[0]['action']);
    }

    public function testQueuedMigrationsAreRunByTheListenerRightAway(): void
    {
        $token = $this->adminToken();
        $type = 'Listen'.bin2hex(random_bytes(5));
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['year' => ['type' => 'integer', 'index' => 'exact']]])->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:listen --drain');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($id.': succeeded', $output);
        $this->assertSame('succeeded', $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['status']);

        // the message is only a trigger: announcing the same migration again is skipped, it is not queued anymore
        [$exitCode, $output] = $this->runConsoleCommand('migration:listen --drain');
        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString($id.': succeeded', $output);
    }

    private function elasticsearchMapping(string $type): array
    {
        $index = 'node_'.strtolower($type);
        $mapping = json_decode(\Safe\file_get_contents('http://elasticsearch:9200/'.$index.'/_mapping'), true);

        return $mapping[$index]['mappings']['properties'] ?? [];
    }

    public function testVectorsAreMappedAndValidated(): void
    {
        $token = $this->adminToken();
        $type = 'Vec'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'name' => ['type' => 'string', 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 64]],
            'embedding' => ['type' => 'vector', 'dimensions' => 3, 'similarity' => 'cosine', 'index' => 'vector'],
            'meta' => ['type' => 'object'],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        // the mapping is applied when the schema is saved, no migration is needed for it
        $this->assertSame(204, $this->runPostRequest('/migration', $token, ['schemaName' => $type])->getStatusCode());
        $mapping = $this->elasticsearchMapping($type);
        $this->assertSame('dense_vector', $mapping['embedding']['type']);
        $this->assertSame(3, $mapping['embedding']['dims']);
        $this->assertTrue($mapping['embedding']['index']);
        $this->assertSame('cosine', $mapping['embedding']['similarity']);
        $this->assertSame(64, $mapping['name']['ignore_above']);
        // every database matches the schema now
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);

        $created = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['name' => 'a', 'embedding' => [0.1, 0.2, 0.3], 'meta' => ['x' => 1]]]);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['embedding' => [0.1, 0.2]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['embedding' => 'abc']]), 400);
    }

    public function testSeveralIndicesAndNarrowMappingsAreApplied(): void
    {
        $token = $this->adminToken();
        $type = 'Idx'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'index' => ['neo4j' => ['exact', 'fulltext'], 'elasticsearch' => 'exact']],
            'summary' => ['type' => 'string'],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        $this->assertSame(['create-index', 'create-index'], array_column(array_filter($plan, static fn (array $step): bool => 'neo4j' === $step['target']), 'action'));
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('succeeded', $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['status']);
        $mapping = $this->elasticsearchMapping($type);
        $this->assertSame('keyword', $mapping['title']['type']);
        $this->assertSame('text', $mapping['summary']['type']);
        $this->assertSame('keyword', $mapping['summary']['fields']['keyword']['type']);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);
    }

    public function testAdditionalPropertiesAreMappedAndValidated(): void
    {
        $token = $this->adminToken();
        $type = 'Add'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'closed' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        // the mapping is applied when the schema is saved, no migration is needed for it
        $this->assertSame(204, $this->runPostRequest('/migration', $token, ['schemaName' => $type])->getStatusCode());
        $index = 'node_'.strtolower($type);
        $mapping = json_decode(\Safe\file_get_contents('http://elasticsearch:9200/'.$index.'/_mapping'), true)[$index]['mappings'];
        $this->assertSame('strict', $mapping['properties']['closed']['dynamic']);
        $this->assertSame('labels.*', $mapping['dynamic_templates'][0]['ember_labels']['path_match']);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);

        $this->assertSame(201, $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['labels' => ['a' => 'x', 'b' => 'y'], 'closed' => ['a' => 1]]])->getStatusCode());
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['closed' => ['b' => 2]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['labels' => ['a' => 5]]]), 400);
    }

    public function testIncompatibleMappingsFailTheMigration(): void
    {
        $token = $this->adminToken();
        $type = 'Inc'.bin2hex(random_bytes(5));
        // the first write maps `code` dynamically as text
        $this->assertSame(201, $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['code' => 'abc']])->getStatusCode());
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['code' => ['type' => 'integer', 'elasticsearch' => ['type' => 'integer']]]])->getStatusCode());
        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        $this->assertContains('incompatible-elasticsearch-mapping', array_column($plan, 'action'));
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame('failed', $data['status']);
        $this->assertStringContainsString("has the type 'text'", $data['error']);
    }

    private function putSchemaWithoutProperties(string $type, string $token): void
    {
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'])->getStatusCode());
    }

    /**
     * Every geo type is mapped in Elasticsearch, gets a 2dsphere index in MongoDB, and the search copy of every geo type
     * is found by a geo query of Elasticsearch; points are also stored in Neo4j.
     */
    public function testGeoPropertiesAreMappedAsGeoFields(): void
    {
        $token = $this->adminToken();
        $type = 'Geo'.bin2hex(random_bytes(5));
        $values = [
            'where' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]],
            'graphWhere' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]],
            'route' => ['type' => 'LineString', 'coordinates' => [[13.3, 52.4], [13.5, 52.6]]],
            'area' => ['type' => 'Polygon', 'coordinates' => [[[13.3, 52.4], [13.5, 52.4], [13.5, 52.6], [13.3, 52.4]]]],
            'spots' => ['type' => 'MultiPoint', 'coordinates' => [[13.4, 52.5], [2.35, 48.85]]],
            'routes' => ['type' => 'MultiLineString', 'coordinates' => [[[13.3, 52.4], [13.5, 52.6]], [[2.3, 48.8], [2.4, 48.9]]]],
            'areas' => ['type' => 'MultiPolygon', 'coordinates' => [[[[13.3, 52.4], [13.5, 52.4], [13.5, 52.6], [13.3, 52.4]]], [[[2.3, 48.8], [2.4, 48.8], [2.4, 48.9], [2.3, 48.8]]]]],
        ];
        $definition = ['mode' => 'partial', 'properties' => [
            'where' => ['type' => 'point', 'index' => 'geo'],
            'graphWhere' => ['type' => 'point', 'storage' => 'graph'],
            'route' => ['type' => 'linestring', 'index' => 'geo'],
            'area' => ['type' => 'polygon', 'index' => 'geo'],
            'spots' => ['type' => 'multipoint', 'index' => 'geo'],
            'routes' => ['type' => 'multilinestring', 'index' => 'geo'],
            'areas' => ['type' => 'multipolygon', 'index' => 'geo'],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $steps = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['_steps'];
        $this->assertCount(6, array_filter($steps, static fn (array $step): bool => 'create-index' === $step['action'] && 'mongodb' === $step['target']));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('succeeded', $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['status']);
        $mapping = $this->elasticsearchMapping($type);
        $this->assertSame('geo_point', $mapping['where']['type']);
        $this->assertSame('geo_point', $mapping['graphWhere']['type']);
        foreach (['route', 'area', 'spots', 'routes', 'areas'] as $name) {
            $this->assertSame('geo_shape', $mapping[$name]['type'], $name);
        }
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);
        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => $values]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $elementId = $this->getUuidFromLocation($response);
        $this->assertEquals($values, array_intersect_key($this->getBody($this->runGetRequest('/'.$elementId, $token))['data'], $values));

        foreach (array_keys($values) as $name) {
            $this->assertSame([$elementId], $this->searchByEnvelope($token, $type, $name, [[13.0, 53.0], [14.0, 52.0]]), $name);
        }
        $this->assertSame([], $this->searchByEnvelope($token, $type, 'where', [[-10.0, 10.0], [-9.0, 9.0]]));
    }

    /**
     * @param array{array{float, float}, array{float, float}} $envelope the top left and bottom right corner, [longitude, latitude]
     *
     * @return list<string> the ids of the elements whose property intersects the envelope
     */
    private function searchByEnvelope(string $token, string $type, string $property, array $envelope): array
    {
        $ids = [];
        // the search documents are written shortly after the element
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $response = $this->runPostRequest('/search', $token, ['steps' => [[
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => ['geo_shape' => [$property => ['shape' => ['type' => 'envelope', 'coordinates' => $envelope], 'relation' => 'intersects']]],
                'parameters' => ['nodeTypes' => [$type]],
            ]]]);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $ids = array_column($this->getBody($response)['results']['elements'], 'id');
            if ([] !== $ids) {
                break;
            }
            usleep(300_000);
        }

        return $ids;
    }

    public function testGeoIndexCreatesATwoDSphereIndexInMongoDb(): void
    {
        $token = $this->adminToken();
        $type = 'GeoIdx'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => ['where' => ['type' => 'point', 'index' => 'geo'], 'plain' => ['type' => 'point']]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $steps = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['_steps'];
        // the collection and the Elasticsearch index were created when the schema was saved
        $this->assertSame(['create-index'], array_column($steps, 'action'));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('succeeded', $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['status']);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);
        $this->assertSame(201, $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['where' => 'POINT (13.4 52.5)']])->getStatusCode());
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['where' => ['type' => 'point']]])->getStatusCode());
        $dropped = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        // the validator was updated when the schema was saved, the index is dropped by a migration
        $this->assertSame(['drop-index'], array_column($dropped, 'action'));
    }

    public function testRawNeo4jIndicesAreCreated(): void
    {
        $token = $this->adminToken();
        $type = 'Raw'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'neo4j' => ['type' => 'text']],
            'year' => ['type' => 'integer'],
            'where' => ['type' => 'point', 'storage' => 'graph', 'neo4j' => ['type' => 'point']],
        ], 'indices' => ['neo4j' => [
            ['name' => 'byYearAndTitle', 'type' => 'range', 'properties' => ['year', 'title']],
            ['name' => 'search', 'type' => 'fulltext', 'properties' => ['title'], 'options' => ['indexConfig' => ['fulltext.analyzer' => 'english']]],
        ]]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $this->assertSame($definition['indices'], $this->getBody($this->runGetRequest('/schema/'.$type, $token))['data']['indices']);
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('succeeded', $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['status']);
        $indices = [];
        foreach ($this->getCypherClient()->run('SHOW INDEXES YIELD name, type, properties WHERE name STARTS WITH $prefix RETURN name, type, properties', ['prefix' => $this->indexPrefix($type)]) as $row) {
            $indices[(string) $row->get('name')] = [(string) $row->get('type'), [...$row->get('properties')]];
        }
        ksort($indices);
        $planner = new Neo4jMigrationPlanner();
        $schema = new SchemaDefinition(ElementKind::NODE, $type);
        $names = $this->getRawIndexNames($type);
        $this->assertSame(['byyearandtitle', 'search'], array_keys($names));
        $this->assertSame([
            $names['byyearandtitle'] => ['RANGE', ['year', 'title']],
            $names['search'] => ['FULLTEXT', ['title']],
            $planner->getRawIndexName($schema, 'title') => ['TEXT', ['title']],
            $planner->getRawIndexName($schema, 'where') => ['POINT', ['where']],
        ], $indices);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);

        $definition['indices']['neo4j'][0]['properties'] = ['title', 'year'];
        $this->assertSame(204, $this->runPatchRequest('/schema/'.$type, $token, ['indices' => $definition['indices']])->getStatusCode());
        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        $this->assertSame(['drop-index', 'create-index'], array_column($plan, 'action'));
    }

    public function testChangedOptionsOfRawIndicesRecreateTheIndex(): void
    {
        $token = $this->adminToken();
        $type = 'Opt'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string']], 'indices' => ['neo4j' => [
            ['name' => 'search', 'type' => 'fulltext', 'properties' => ['title'], 'options' => ['indexConfig' => ['fulltext.analyzer' => 'english']]],
        ]]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $this->runMigration($type, $token, 'succeeded');
        $old = $this->getRawIndexNames($type)['search'];

        $definition['indices']['neo4j'][0]['options']['indexConfig']['fulltext.analyzer'] = 'german';
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'];
        $this->assertSame(['drop-index', 'create-index'], array_column($plan, 'action'));
        $this->assertSame($old, $plan[0]['name']);
        $this->runMigration($type, $token, 'succeeded');

        $new = $this->getRawIndexNames($type)['search'];
        $this->assertNotSame($old, $new);
        $analyzer = $this->getCypherClient()->run('SHOW INDEXES YIELD name, options WHERE name = $name RETURN options', ['name' => $new])->first()->get('options')['indexConfig']['fulltext.analyzer'];
        $this->assertSame('german', $analyzer);
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps']);

        // the options are part of the hash of the name, so the index is renamed
        $before = $this->getRawIndexNames($type)['search'];
        unset($definition['indices']['neo4j'][0]['options']);
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $this->runMigration($type, $token, 'succeeded');
        $after = $this->getRawIndexNames($type);
        $this->assertSame(['search'], array_keys($after));
        $this->assertNotSame($before, $after['search']);
    }

    public function testRawIndicesWhichNeo4jRejectsFailTheMigration(): void
    {
        $token = $this->adminToken();
        $type = 'Rej'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'neo4j' => ['type' => 'text', 'options' => ['indexProvider' => 'does-not-exist-1.0']]],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());

        $data = $this->runMigration($type, $token, 'failed');

        $step = array_values(array_filter($data['_steps'], static fn (array $step): bool => 'create-index' === $step['action']))[0];
        $this->assertSame('failed', $step['status']);
        $this->assertStringContainsString('does-not-exist-1.0', $step['error']);
        $this->assertSame(0, $this->getCypherClient()->run('SHOW INDEXES YIELD name WHERE name STARTS WITH $prefix RETURN count(name) AS c', ['prefix' => $this->indexPrefix($type)])->first()->get('c'));
        $this->assertContains('create-index', array_column($this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'], 'action'), 'the index is still missing');
    }

    /**
     * Nested properties are stored in MongoDB and indexed there, with dot paths; points which are stored in Neo4j get a
     * point index of Neo4j.
     */
    public function testNestedPropertiesAreIndexedInMongoDb(): void
    {
        $token = $this->adminToken();
        $type = 'Nest'.bin2hex(random_bytes(5));
        $definition = ['mode' => 'partial', 'properties' => [
            'summary' => ['type' => 'string', 'storage' => 'document', 'index' => 'fulltext'],
            'address' => ['type' => 'object', 'properties' => [
                'city' => ['type' => 'string', 'index' => ['exact', 'fulltext']],
                'location' => ['type' => 'point', 'index' => 'geo'],
            ]],
            'authors' => ['type' => 'list', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'index' => ['default' => 'exact', 'elasticsearch' => 'exact']]]]],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'index' => 'exact']],
            'spot' => ['type' => 'point', 'storage' => 'graph', 'index' => 'geo'],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());

        $this->runMigration($type, $token, 'succeeded');

        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $token))['steps'], 'the existing indices, also the text index, are recognized');
        $collection = $this->getMongoClientDatabase()->selectCollection($type);
        $names = array_map(static fn (IndexInfo $index): string => $index->getName(), iterator_to_array($collection->listIndexes(), false));
        $mongoPlanner = new MongoMigrationPlanner();
        $schema = new SchemaDefinition(ElementKind::NODE, $type);
        foreach ([['address.city', 'exact'], ['address.location', 'geo'], ['authors.name', 'exact'], ['tags', 'exact']] as [$path, $intent]) {
            $this->assertContains($mongoPlanner->getIndexName($schema, $path, SchemaIndexIntent::from($intent)), $names);
        }
        $this->assertContains($mongoPlanner->getTextIndexName($schema), $names);
        $this->assertSame('POINT', $this->getCypherClient()->run('SHOW INDEXES YIELD name, type WHERE name = $name RETURN type', ['name' => (new Neo4jMigrationPlanner())->getIndexName($schema, 'spot', SchemaIndexIntent::GEO)])->first()->get('type'));
        $this->assertSame('keyword', $this->elasticsearchMapping($type)['authors']['properties']['name']['type']);

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => [
            'summary' => 'A harbour city',
            'address' => ['city' => 'Hamburg', 'location' => ['type' => 'Point', 'coordinates' => [10.0, 53.55]]],
            'authors' => [['name' => 'Ada'], ['name' => 'Grace']],
            'tags' => ['north', 'port'],
            'spot' => 'POINT (10 53.55)',
        ]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $id = $this->getUuidFromLocation($response);
        foreach ([['address.city' => 'Hamburg'], ['authors.name' => 'Grace'], ['tags' => 'port'], ['$text' => ['$search' => 'harbour']], ['$text' => ['$search' => 'hamburg']]] as $filter) {
            $this->assertSame([$id], array_map(static fn ($document): string => (string) $document['_id'], $collection->find($filter)->toArray()), json_encode($filter) ?: '');
        }
        $plan = json_encode($this->getMongoClientDatabase()->command(['explain' => ['find' => $type, 'filter' => ['authors.name' => 'Ada']], 'verbosity' => 'queryPlanner'])->toArray()) ?: '';
        $this->assertStringContainsString($mongoPlanner->getIndexName($schema, 'authors.name', SchemaIndexIntent::EXACT), $plan, 'the query uses the index');
    }

    private function getMongoClientDatabase(): \MongoDB\Database
    {
        return (new MongoClient($_ENV['MONGO_AUTH']))->selectDatabase('ember-nexus');
    }

    /**
     * Clients extend built-in schemas    /**
     * Clients extend built-in schemas: what they add survives `schema:sync`, which repairs the built-in part.
     */
    public function testExtensionsOfBuiltInSchemasSurviveSchemaSync(): void
    {
        $token = $this->adminToken();
        $definition = ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'neo4j' => ['type' => 'range']],
        ], 'indices' => ['neo4j' => [['name' => 'byTitle', 'type' => 'text', 'properties' => ['title']]]]];
        try {
            $this->assertSame(204, $this->runPutRequest('/schema/Group', $token, $definition)->getStatusCode());
            $this->runMigration('Group', $token, 'succeeded');
            $this->assertSame(['bytitle'], array_keys($this->getRawIndexNames('Group')));

            [$exitCode, $output] = $this->runConsoleCommand('schema:sync');

            $this->assertSame(0, $exitCode, $output);
            $data = $this->getBody($this->runGetRequest('/schema/Group', $token))['data'];
            $this->assertSame(['type' => 'range'], $data['properties']['title']['neo4j']);
            $this->assertSame($definition['indices'], $data['indices']);
            $this->assertSame([], $this->getBody($this->runGetRequest('/schema/Group/plan', $token))['steps']);
        } finally {
            $this->assertSame(204, $this->runDeleteRequest('/schema/Group', $token)->getStatusCode());
            $this->runMigration('Group', $token, 'succeeded');
        }
        $this->assertSame([], $this->getRawIndexNames('Group'));
    }

    /**
     * Plans, queues and runs the migration of a schema.
     *
     * @return array<string, mixed> the data of the migration after it ran
     */
    private function runMigration(string $type, string $token, string $expectedStatus): array
    {
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());
        [$exitCode, $output] = $this->runConsoleCommand('migration:run');
        $this->assertSame(0, $exitCode, $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame($expectedStatus, $data['status'], json_encode($data['_steps'] ?? null) ?: '');

        return $data;
    }

    private function indexPrefix(string $type): string
    {
        return SchemaIndexNameHelper::PREFIX.SchemaIndexNameHelper::slug($type).'_';
    }

    /**
     * @return array<string, string> the names of the raw composite indices of the type in Neo4j, by the slug of the name in the schema
     */
    private function getRawIndexNames(string $type): array
    {
        $names = [];
        $prefix = $this->indexPrefix($type);
        foreach ($this->getCypherClient()->run('SHOW INDEXES YIELD name WHERE name STARTS WITH $prefix RETURN name', ['prefix' => $prefix]) as $row) {
            if (1 === preg_match('/^'.preg_quote($prefix, '/').'(.+)_composite_[0-9a-f]{8}$/', (string) $row->get('name'), $matches)) {
                $names[$matches[1]] = (string) $row->get('name');
            }
        }
        ksort($names);

        return $names;
    }
}
