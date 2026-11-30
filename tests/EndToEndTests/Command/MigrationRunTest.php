<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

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
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['year' => ['type' => 'integer']]])->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schema' => $type]));
        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/run', $id), $token, [])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($id.': succeeded', $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame('succeeded', $data['status']);
        $this->assertSame('succeeded', $data['_steps'][0]['status']);
        $this->assertSame([], $this->getBody($this->runPostRequest(sprintf('/schema/%s/plan', $type), $token, []))['steps']);
        $this->assertSame(204, $this->runPostRequest('/migration', $token, ['schema' => $type])->getStatusCode());

        $this->putSchemaWithoutProperties($type, $token);
        $plan = $this->getBody($this->runPostRequest(sprintf('/schema/%s/plan', $type), $token, []))['steps'];
        $this->assertSame('drop-index', $plan[0]['action']);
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
            'name' => ['type' => 'keyword', 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 64]],
            'embedding' => ['type' => 'vector', 'dimensions' => 3, 'similarity' => 'cosine'],
            'meta' => ['type' => 'object'],
        ]];
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, $definition)->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schema' => $type]));
        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/run', $id), $token, [])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame('succeeded', $data['status'], json_encode($data));
        $mapping = $this->elasticsearchMapping($type);
        $this->assertSame('dense_vector', $mapping['embedding']['type']);
        $this->assertSame(3, $mapping['embedding']['dims']);
        $this->assertSame(64, $mapping['name']['ignore_above']);
        // every database matches the schema now
        $this->assertSame([], $this->getBody($this->runPostRequest(sprintf('/schema/%s/plan', $type), $token, []))['steps']);

        $created = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['name' => 'a', 'embedding' => [0.1, 0.2, 0.3], 'meta' => ['x' => 1]]]);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['embedding' => [0.1, 0.2]]]), 400);
        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $type, 'data' => ['embedding' => 'abc']]), 400);
    }

    public function testIncompatibleMappingsFailTheMigration(): void
    {
        $token = $this->adminToken();
        $type = 'Inc'.bin2hex(random_bytes(5));
        // the first write maps `code` dynamically as text
        $this->assertSame(201, $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['code' => 'abc']])->getStatusCode());
        $this->assertSame(200, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['code' => ['type' => 'integer', 'elasticsearch' => ['type' => 'integer']]]])->getStatusCode());
        $plan = $this->getBody($this->runPostRequest(sprintf('/schema/%s/plan', $type), $token, []))['steps'];
        $this->assertContains('incompatible-elasticsearch-mapping', array_column($plan, 'action'));
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schema' => $type]));
        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/run', $id), $token, [])->getStatusCode());

        [$exitCode, $output] = $this->runConsoleCommand('migration:run');

        $this->assertSame(0, $exitCode, $output);
        $data = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data'];
        $this->assertSame('failed', $data['status']);
        $this->assertStringContainsString("has the type 'text'", $data['error']);
    }

    private function putSchemaWithoutProperties(string $type, string $token): void
    {
        $this->assertSame(200, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'])->getStatusCode());
    }
}
