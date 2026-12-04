<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PatchMigrationTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability schema.manage */
    private const string TOKEN = 'secret-token:oP1d1n8nXDUJE8OJBBBnWI';

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function prepare(string $method, string $url, ?array $body): void
    {
        $response = $this->runRequest($method, $url, self::TOKEN, $body);
        $this->assertContains($response->getStatusCode(), [200, 201, 204]);
    }

    private function createMigration(): string
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPostRequest('/migration', self::TOKEN, ['schemaName' => 'Library']);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getUuidFromLocation($response);
    }

    public function testPatchMigrationSuccess(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runPatchRequest(sprintf('/migration/%s', $migrationId), 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['status' => 'queued']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/204-response-header.txt',
            $response
        );
    }

    public function testPatchMigrationFailure401(): void
    {
        $response = $this->runPatchRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'tokenDoesNotExist', ['status' => 'queued']);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchMigrationFailure403(): void
    {
        $response = $this->runPatchRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'secret-token:CyaKxnk96PsdwFZnSfUK8a', ['status' => 'queued']);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchMigrationFailure404(): void
    {
        $response = $this->runPatchRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['status' => 'queued']);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/404-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchMigrationFailure409(): void
    {
        $migrationId = $this->createMigration();
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $migrationId), self::TOKEN, ['status' => 'queued'])->getStatusCode());
        $response = $this->runPatchRequest(sprintf('/migration/%s', $migrationId), 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['status' => 'queued']);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/409-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchMigrationFailure400(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runPatchRequest(sprintf('/migration/%s', $migrationId), self::TOKEN, ['status' => 'running']);
        $this->assertIsProblemResponse($response, 400);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/400-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchMigrationFailure412(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runPatchRequest(sprintf('/migration/%s', $migrationId), self::TOKEN, ['status' => 'queued'], ['If-Match' => '"doesNotMatch"']);
        $this->assertIsProblemResponse($response, 412);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/412-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-migration/412-response-body.json',
            $response,
            true,
            []
        );
    }
}
