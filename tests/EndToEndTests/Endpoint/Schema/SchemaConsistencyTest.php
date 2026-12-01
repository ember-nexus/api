<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Factory\Type\RedisKeyFactory;
use App\Tests\EndToEndTests\BaseRequestTestCase;
use Predis\Client as RedisClient;

/**
 * Placement changes while no values have to move, the write lock of types, the `default` schema, reads without side
 * effects and the protection of the relations of the schema feature.
 */
class SchemaConsistencyTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private function getRedis(): RedisClient
    {
        return new RedisClient($_ENV['REDIS_AUTH']);
    }

    private function createTestElement(string $type, array $data): string
    {
        $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => $data]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->getUuidFromLocation($response);
    }

    public function testPlacementCanBeChangedWhileNoValuesHaveToMove(): void
    {
        $type = $this->newLabel('Place');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string']]])->getStatusCode());

        // no elements yet: the placement of the whole type can change
        $this->assertSame(204, $this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string']], 'placement' => ['search' => false]])->getStatusCode());

        $this->createTestElement($type, ['a' => 'value']);

        // a new property without values can be placed anywhere
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string', 'storage' => 'document']], 'placement' => ['search' => false]]);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        // values of `a` exist, they would have to move
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'storage' => 'document'], 'b' => ['type' => 'string', 'storage' => 'document']], 'placement' => ['search' => false]]);
        $this->assertIsProblemResponse($response, 409);
        $this->assertStringStartsWith('properties.a (storage, search)', $this->getBody($response)['detail']);

        // the type has elements, its placement is fixed now
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string', 'storage' => 'document']]]);
        $this->assertIsProblemResponse($response, 409);
        $this->assertStringStartsWith('placement', $this->getBody($response)['detail']);
    }

    public function testStatingTheDefaultDatabaseOfAPropertyIsNoMove(): void
    {
        $type = $this->newLabel('Place');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => ['meta' => ['type' => 'object']]])->getStatusCode());
        $this->createTestElement($type, ['meta' => ['x' => 1]]);

        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => ['meta' => ['type' => 'object', 'storage' => 'document', 'search' => true]]]);

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testWritesOfALockedTypeAreRefused(): void
    {
        $type = $this->newLabel('Locked');
        $id = $this->createTestElement($type, ['a' => 1]);
        $key = (string) (new RedisKeyFactory())->getTypeWriteLockRedisKey($type);
        $redis = $this->getRedis();
        $redis->set($key, 'test', 'PX', 60_000);
        try {
            $this->assertIsProblemResponse($this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => ['a' => 2]]), 423);
            $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $this->getSchemaAdminToken(), ['a' => 3]), 423);
            $this->assertIsProblemResponse($this->runDeleteRequest('/'.$id, $this->getSchemaAdminToken()), 423);
            $this->assertIsProblemResponse($this->putSchema($type, ['mode' => 'partial', 'properties' => ['a' => ['type' => 'integer']]]), 423);
            // reads are not affected
            $this->assertSame(200, $this->runGetRequest('/'.$id, $this->getSchemaAdminToken())->getStatusCode());
        } finally {
            $redis->del([$key]);
        }
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $this->getSchemaAdminToken(), ['a' => 3])->getStatusCode());
    }

    public function testOutdatedVersionsAreAConflict(): void
    {
        $type = $this->newLabel('Version');
        $this->assertSame(201, $this->putSchema($type, $this->bookDefinition())->getStatusCode());
        $version = $this->getSchemaData($type)['version'];

        $this->assertSame(204, $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['version' => $version, 'mode' => 'strict'])->getStatusCode());
        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['version' => $version, 'mode' => 'partial']), 409);
        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['version' => (string) ($version + 1), 'mode' => 'partial']), 400);
        $this->assertSame('strict', $this->getSchemaData($type)['mode']);
    }

    public function testTheDefaultSchemaOnlyAcceptsThePlacement(): void
    {
        $response = $this->runPatchRequest('/schema/default', $this->getSchemaAdminToken(), ['properties' => ['a' => ['type' => 'string']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringStartsWith('properties:', $this->getBody($response)['detail']);
    }

    public function testTypesDifferingOnlyInTheirCaseAreAConflict(): void
    {
        $type = $this->newLabel('Case');
        $this->assertSame(201, $this->putSchema($type, $this->bookDefinition())->getStatusCode());

        // `CAse…` instead of `Case…`
        $response = $this->putSchema('CA'.substr($type, 2), $this->bookDefinition());

        $this->assertIsProblemResponse($response, 409);
        $this->assertStringContainsString('only in its case', $this->getBody($response)['detail']);
    }

    public function testLongStringsWhichTheSchemaPlacesInTheGraphAreRejected(): void
    {
        $type = $this->newLabel('Graph');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => ['text' => ['type' => 'string', 'storage' => 'graph']]])->getStatusCode());

        $this->createTestElement($type, ['text' => str_repeat('a', 1024)]);
        $this->assertIsProblemResponse($this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => ['text' => str_repeat('a', 1025)]]), 400);
        $this->assertIsProblemResponse($this->putSchema($this->newLabel('Graph'), ['mode' => 'partial', 'properties' => ['text' => ['type' => 'string', 'storage' => 'graph', 'maxLength' => 2000]]]), 400);
    }

    public function testReadingTheSchemaOfATypeWithoutSchemaNodeCreatesNothing(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest('/schema/'.$this->newLabel('Ghost'), $this->getSchemaAdminToken()), 404);
    }

    public function testRelationsOfTheSchemaFeatureAreReserved(): void
    {
        $type = $this->newLabel('Reserved');
        $start = $this->createTestElement($type, ['a' => 1]);
        $end = $this->createTestElement($type, ['a' => 2]);
        foreach (['HAS_REVISION', 'HAS_MIGRATION'] as $relationType) {
            $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $relationType, 'start' => $start, 'end' => $end, 'data' => []]);
            $this->assertIsProblemResponse($response, 400);
        }
    }

    public function testEtagsOfMigrationsAreOnlyCalculatedForMigrations(): void
    {
        $elementId = $this->createTestElement($this->newLabel('NoMigration'), ['a' => 1]);

        $response = $this->runGetRequest('/migration/'.$elementId, $this->getSchemaAdminToken(), ['If-None-Match' => '"anything"']);

        $this->assertIsProblemResponse($response, 404);
    }
}
