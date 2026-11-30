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
            'title' => ['type' => 'string'],
            'year' => ['type' => 'integer'],
            'body' => ['type' => 'text'],
        ]]);

        return $type;
    }

    private function generate(string $type): string
    {
        $response = $this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schema' => $type]);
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

        $response = $this->runPostRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken(), []);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->getBody($response);
        $this->assertSame('_SchemaPlan', $body['type']);
        $this->assertSame($type, $body['schema']);
        $this->assertSame(
            ['create-index', 'create-index', 'create-collection', 'create-elasticsearch-index'],
            array_map(static fn (array $step): string => $step['action'], $body['steps'])
        );
        $this->assertSame(['neo4j', 'neo4j', 'mongodb', 'elasticsearch'], array_map(static fn (array $step): string => $step['target'], $body['steps']));
        $this->assertArrayNotHasKey('statement', $body['steps'][0]);
        $this->assertSame(200, $this->runPostRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken(), [])->getStatusCode());
    }

    public function testSchemasWithoutIndexablePropertiesHaveNothingToMigrate(): void
    {
        $type = $this->newLabel('Plain');
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertSame([], $this->getBody($this->runPostRequest(sprintf('/schema/%s/plan', $type), $this->getSchemaAdminToken(), []))['steps']);
        $this->assertSame(204, $this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schema' => $type])->getStatusCode());
    }

    public function testGeneratedMigrationsArePendingAndConnectedToTheSchema(): void
    {
        $type = $this->typeWithIndexableProperties();
        $id = $this->generate($type);

        $data = $this->getMigration($id);

        $this->assertSame('pending', $data['status']);
        $this->assertSame($type, $data['schemaName']);
        $this->assertSame(4, $data['stepCount']);
        $this->assertSame('pending', $data['_steps'][0]['status']);
        $this->assertStringContainsString('CREATE', $data['_steps'][0]['statement']);
        $response = $this->runGetRequest('/migration?pageSize=100', $this->getSchemaAdminToken());
        $this->assertIsCollectionResponse($response);
        $this->assertContains($id, array_map(static fn (array $node): string => $node['id'], $this->getBody($response)['nodes']));
    }

    public function testRunQueuesTheMigration(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());

        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/run', $id), $this->getSchemaAdminToken(), [])->getStatusCode());

        $this->assertSame('queued', $this->getMigration($id)['status']);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/run', $id), $this->getSchemaAdminToken(), []), 409);
    }

    public function testCancelledMigrationsCanNotBeQueued(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());

        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/cancel', $id), $this->getSchemaAdminToken(), [])->getStatusCode());

        $this->assertSame('cancelled', $this->getMigration($id)['status']);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/run', $id), $this->getSchemaAdminToken(), []), 409);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/retry', $id), $this->getSchemaAdminToken(), []), 409);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/cancel', $id), $this->getSchemaAdminToken(), []), 409);
    }

    public function testUnknownMigrationsAreNotFound(): void
    {
        $token = $this->getSchemaAdminToken();
        $unknown = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

        $this->assertIsProblemResponse($this->runGetRequest('/migration/'.$unknown, $token), 404);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/run', $unknown), $token, []), 404);
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $token, ['schema' => $this->newLabel('Nope')]), 404);
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/schema/%s/plan', $this->newLabel('Nope')), $token, []), 404);
    }

    public function testInvalidBodyIsRejected(): void
    {
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $this->getSchemaAdminToken(), []), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schema' => 3]), 400);
    }

    public function testEverythingNeedsTheCapability(): void
    {
        $id = $this->generate($this->typeWithIndexableProperties());
        $user = $this->registerSchemaTestUser();

        foreach ([null, $this->getAdminWithoutCapabilityToken(), $user['token']] as $token) {
            $this->assertIsProblemResponse($this->runGetRequest('/migration', $token), 403);
            $this->assertIsProblemResponse($this->runGetRequest('/migration/'.$id, $token), 403);
            $this->assertIsProblemResponse($this->runPostRequest('/migration', $token, ['schema' => 'Data']), 403);
            $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/run', $id), $token, []), 403);
            $this->assertIsProblemResponse($this->runPostRequest(sprintf('/migration/%s/cancel', $id), $token, []), 403);
            $this->assertIsProblemResponse($this->runPostRequest('/schema/Data/plan', $token, []), 403);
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
