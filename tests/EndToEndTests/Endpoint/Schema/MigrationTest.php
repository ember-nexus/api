<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class MigrationTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private function typeWithIndexableProperties(): string
    {
        $type = $this->newLabel('Mig');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string', 'index' => 'fulltext'],
            'year' => ['type' => 'integer', 'index' => 'exact'],
            'body' => ['type' => 'object'],
        ]]);

        return $type;
    }

    private function generate(string $type): string
    {
        $response = $this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schemaName' => $type]);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function getMigration(string $id): array
    {
        $response = $this->runGetRequest('/migration/'.$id, $this->getSchemaAdminToken());
        $this->assertIsNodeResponse($response, 'Migration');

        return $this->getBody($response)['data'];
    }

    public function testPlanListsTheStepsWithoutChangingAnything(): void
    {
        $type = $this->typeWithIndexableProperties();

        $response = $this->runGetRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken());

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->getBody($response);
        $this->assertSame('_MigrationPlan', $body['type']);
        $this->assertSame($type, $body['schemaName']);
        $this->assertSame('node', $body['kind']);
        $this->assertSame(1, $body['schemaVersion']);
        // the MongoDB collection and the Elasticsearch index were created when the schema was saved, only indices remain
        $this->assertSame(
            ['create-index', 'create-index'],
            array_map(static fn (array $step): string => $step['action'], $body['steps'])
        );
        $this->assertSame(['neo4j', 'neo4j'], array_map(static fn (array $step): string => $step['target'], $body['steps']));
        // the plan shows the steps the way a migration which is created now stores them, without the state of a run
        foreach ($body['steps'] as $step) {
            $this->assertIsString($step['statement']);
            $this->assertStringContainsString('CREATE', $step['statement']);
            $this->assertFalse($step['blocking']);
            $this->assertArrayNotHasKey('status', $step);
            $this->assertArrayNotHasKey('error', $step);
        }
        $this->assertSame(200, $this->runGetRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken())->getStatusCode());
    }

    public function testPlanOfAMigrationEqualsTheStepsOfTheGeneratedMigration(): void
    {
        $type = $this->typeWithIndexableProperties();

        $plan = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken()))['steps'];
        $migration = $this->getMigration($this->generate($type));

        $this->assertSame($plan, array_map(static fn (array $step): array => array_diff_key($step, ['status' => true, 'error' => true]), $migration['_steps']));
        $this->assertSame(['pending'], array_values(array_unique(array_column($migration['_steps'], 'status'))));
    }

    public function testOnlyRequestedIndicesArePlanned(): void
    {
        $type = $this->newLabel('Idx');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'a' => ['type' => 'string'],
            'b' => ['type' => 'string', 'index' => 'exact'],
            'c' => ['type' => 'string', 'index' => ['default' => 'exact', 'neo4j' => false]],
        ]]);

        $steps = $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken()))['steps'];

        $neo4j = array_values(array_filter($steps, static fn (array $step): bool => 'neo4j' === $step['target']));
        $this->assertCount(1, $neo4j);
        $this->assertMatchesRegularExpression('/_b_exact_[0-9a-f]{8}$/', $neo4j[0]['name']);
    }

    public function testSchemasWithoutIndexablePropertiesHaveNothingToMigrate(): void
    {
        $type = $this->newLabel('Plain');
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken()))['steps']);
        $this->assertSame(204, $this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schemaName' => $type])->getStatusCode());
    }

    public function testGeneratedMigrationsArePendingAndConnectedToTheSchema(): void
    {
        $type = $this->typeWithIndexableProperties();
        $id = $this->generate($type);

        $data = $this->getMigration($id);

        $this->assertSame('pending', $data['status']);
        $this->assertSame($type, $data['schemaName']);
        $this->assertSame(2, $data['stepCount']);
        $this->assertSame('pending', $data['_steps'][0]['status']);
        $this->assertStringContainsString('CREATE', $data['_steps'][0]['statement']);
        $response = $this->runGetRequest('/migration?pageSize=100', $this->getSchemaAdminToken());
        $this->assertIsCollectionResponse($response);
        $this->assertContains($id, array_map(static fn (array $node): string => $node['id'], $this->getBody($response)['nodes']));
    }

    public function testRunQueuesTheMigration(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());

        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $this->getSchemaAdminToken(), ['status' => 'queued'])->getStatusCode());

        $this->assertSame('queued', $this->getMigration($id)['status']);
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $this->getSchemaAdminToken(), ['status' => 'queued']), 409);
    }

    public function testOnlyTheStatusQueuedOrCancelledCanBeSet(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());
        $token = $this->getSchemaAdminToken();

        foreach (['running', 'succeeded', 'failed', 'pending', 'unknown', 5, null] as $status) {
            $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => $status]), 400);
        }
        $response = $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued', 'stepCount' => 0]);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringStartsWith('stepCount:', (string) $this->getBody($response)['detail']);
        $this->assertSame('pending', $this->getMigration($id)['status'], 'a rejected request changes nothing');
    }

    public function testCancelledMigrationsCanNotBeQueued(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());

        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $this->getSchemaAdminToken(), ['status' => 'cancelled'])->getStatusCode());

        $this->assertSame('cancelled', $this->getMigration($id)['status']);
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $this->getSchemaAdminToken(), ['status' => 'queued']), 409);
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $this->getSchemaAdminToken(), ['status' => 'cancelled']), 409);
    }

    public function testMigrationsHaveAnEtagWhichChangesWithTheStatus(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());
        $token = $this->getSchemaAdminToken();

        $etag = $this->runGetRequest('/migration/'.$id, $token)->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->runGetRequest('/migration/'.$id, $token, ['If-None-Match' => $etag])->getStatusCode());

        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'], ['If-Match' => '"wrong"']), 412);
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'], ['If-Match' => $etag])->getStatusCode());

        $this->assertNotSame($etag, $this->runGetRequest('/migration/'.$id, $token)->getHeaderLine('ETag'));
    }

    public function testUnknownMigrationsAreNotFound(): void
    {
        $token = $this->getSchemaAdminToken();
        $unknown = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

        $this->assertIsProblemResponse($this->runGetRequest('/migration/'.$unknown, $token), 404);
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $unknown), $token, ['status' => 'queued']), 404);
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $token, ['schemaName' => $this->newLabel('Nope')]), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/schema/%s/plan', $this->newLabel('Nope')), $token), 404);
    }

    public function testInvalidBodyIsRejected(): void
    {
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $this->getSchemaAdminToken(), []), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schemaName' => 3]), 400);
    }

    public function testEverythingNeedsTheCapability(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());
        $user = $this->registerSchemaTestUser();

        foreach ([null, $this->getAdminWithoutCapabilityToken(), $user['token']] as $token) {
            $this->assertIsProblemResponse($this->runGetRequest('/migration', $token), 403);
            $this->assertIsProblemResponse($this->runGetRequest('/migration/'.$id, $token), 403);
            $this->assertIsProblemResponse($this->runPostRequest('/migration', $token, ['schemaName' => 'Data']), 403);
            $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued']), 403);
            $this->assertIsProblemResponse($this->runGetRequest('/schema/Data/plan', $token), 403);
        }
    }

    public function testMigrationsCanNotBeChangedGenerically(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());
        $this->grantAdminAccess($id, 'UPDATE');
        $this->grantAdminAccess($id, 'DELETE');
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['data' => ['status' => 'succeeded']]), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest('/'.$id, $token), 403);
    }
}
