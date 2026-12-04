<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetMigrationTest extends BaseRequestTestCase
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

    public function testGetMigrationSuccess(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runGetRequest(sprintf('/migration/%s', $migrationId), 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/200-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/200-response-body.json',
            $response,
            true,
            ['"id":', '"createdAt"', '"updatedAt"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"', '"_steps"']
        );
    }

    public function testGetMigrationRedirect304(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runGetRequest(sprintf('/migration/%s', $migrationId), self::TOKEN);
        $etag = $response->getHeader('ETag');
        $response = $this->runGetRequest(sprintf('/migration/%s', $migrationId), self::TOKEN, ['If-None-Match' => $etag]);
        $this->assertNotModifiedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/304-response-header.txt',
            $response
        );
    }

    public function testGetMigrationFailure401(): void
    {
        $response = $this->runGetRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetMigrationFailure403(): void
    {
        $response = $this->runGetRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'secret-token:CyaKxnk96PsdwFZnSfUK8a');
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetMigrationFailure404(): void
    {
        $response = $this->runGetRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-migration/404-response-body.json',
            $response,
            true,
            []
        );
    }
}
