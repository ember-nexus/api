<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PostMigrationCancelTest extends BaseRequestTestCase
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
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true], 'year' => ['type' => 'integer'], 'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPostRequest('/migration', self::TOKEN, ['schema' => 'Library']);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getUuidFromLocation($response);
    }

    public function testPostMigrationCancelSuccess(): void
    {
        $migrationId = $this->createMigration();
        $response = $this->runPostRequest(sprintf('/migration/%s/cancel', $migrationId), 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', []);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/204-response-header.txt',
            $response
        );
    }

    public function testPostMigrationCancelFailure401(): void
    {
        $response = $this->runPostRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl/cancel', 'tokenDoesNotExist', []);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationCancelFailure403(): void
    {
        $response = $this->runPostRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl/cancel', 'secret-token:CyaKxnk96PsdwFZnSfUK8a', []);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationCancelFailure404(): void
    {
        $response = $this->runPostRequest('/migration/02IiNr0GPGCa4HzqSQ6Lovja18rcTKC7JIHxl/cancel', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', []);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/404-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationCancelFailure409(): void
    {
        $migrationId = $this->createMigration();
        $this->assertSame(204, $this->runPostRequest(sprintf('/migration/%s/cancel', $migrationId), self::TOKEN, [])->getStatusCode());
        $response = $this->runPostRequest(sprintf('/migration/%s/cancel', $migrationId), 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', []);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration-cancel/409-response-body.json',
            $response,
            true,
            []
        );
    }
}
