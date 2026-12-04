<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Concepts;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Symfony\Component\Process\Process;

/**
 * The requests of the guides "Defining a schema" and "Writing schema rules", in the order of the guides: a token is created, the schema `Place` is
 * defined, planned and migrated, and an element is written and read back in both geometry formats. The request
 * bodies are the recordings which the guide shows, the responses are compared with them.
 */
class PlaceSchemaTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/concepts/place-schema/';
    private const array IGNORED = ['"id":', '"createdAt"', '"updatedAt"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"', '"token"', '"migration"'];

    private static string $token = '';
    private static string $migrationId = '';
    private static string $elementId = '';

    /**
     * @return array<string, mixed>
     */
    private function getRecordedRequest(string $name): array
    {
        /** @var array<string, mixed> $body */
        $body = \Safe\json_decode(\Safe\file_get_contents(\Safe\realpath(self::PATH_TO_ROOT.self::RECORDINGS.$name)), true);

        return $body;
    }

    private function assertBody(string $name, \Psr\Http\Message\ResponseInterface $response): void
    {
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.$name, $response, true, self::IGNORED);
    }

    private function assertHeaders(string $name, \Psr\Http\Message\ResponseInterface $response): void
    {
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.$name, $response, ['Content-Length']);
    }

    public function testCreateToken(): void
    {
        $response = $this->runPostRequest('/token', null, $this->getRecordedRequest('post-token-request-body.json'));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertBody('post-token-response-body.json', $response);
        /** @var array{token: string} $body */
        $body = \Safe\json_decode((string) $response->getBody(), true);
        self::$token = $body['token'];
    }

    public function testPutSchema(): void
    {
        $response = $this->runPutRequest('/schema/Place', self::$token, $this->getRecordedRequest('put-schema-request-body.json'));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('/schema/Place', $response->getHeaderLine('Location'));

        $response = $this->runGetRequest('/schema/Place', self::$token);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertBody('get-schema-response-body.json', $response);
    }

    public function testPlan(): void
    {
        $response = $this->runGetRequest('/schema/Place/plan', self::$token);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertBody('plan-response-body.json', $response);
    }

    public function testCreateAndRunMigration(): void
    {
        $response = $this->runPostRequest('/migration', self::$token, $this->getRecordedRequest('post-migration-request-body.json'));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertHeaders('post-migration-response-header.txt', $response);
        self::$migrationId = $this->getUuidFromLocation($response);

        $response = $this->runPatchRequest(sprintf('/migration/%s', self::$migrationId), self::$token, ['status' => 'queued']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        // the migration of this test by its id: without a tty, `migration:run` without id is the cron sweep, which
        // terminates early where cron is disabled (DISABLE_CRON, e.g. in CI)
        $process = new Process(['php', 'bin/console', 'migration:run', self::$migrationId], self::PATH_TO_ROOT);
        $process->setTimeout(120);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        $response = $this->runGetRequest('/migration/'.self::$migrationId, self::$token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertBody('get-migration-response-body.json', $response);
    }

    public function testCreateElement(): void
    {
        $response = $this->runPostRequest('/', self::$token, $this->getRecordedRequest('create-request-body.json'));
        $this->assertIsCreatedResponse($response);
        $this->assertHeaders('create-response-header.txt', $response);
        self::$elementId = $this->getUuidFromLocation($response);
    }

    public function testGetElement(): void
    {
        $response = $this->runGetRequest('/'.self::$elementId, self::$token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertBody('get-response-body.json', $response);
    }

    public function testGetElementAsWkt(): void
    {
        $response = $this->runGetRequest('/'.self::$elementId, self::$token, ['Prefer' => 'geometry=wkt']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeaders('get-wkt-response-header.txt', $response);
        $this->assertBody('get-wkt-response-body.json', $response);
    }

    /**
     * The guide "Writing schema rules" continues with the same schema.
     */
    public function testRuleRejectsInvalidElement(): void
    {
        $rules = 'tests/Recordings/concepts/schema-rules/';
        $response = $this->runPatchRequest('/schema/Place', self::$token, $this->getRecordedRequest('../schema-rules/patch-schema-request-body.json'));
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $response = $this->runPostRequest('/', self::$token, $this->getRecordedRequest('../schema-rules/create-rejected-request-body.json'));
        $this->assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, $rules.'create-rejected-response-body.json', $response);
    }
}
