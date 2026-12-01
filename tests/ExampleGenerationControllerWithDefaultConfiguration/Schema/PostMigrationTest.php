<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PostMigrationTest extends BaseRequestTestCase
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

    public function testPostMigrationSuccess(): void
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPostRequest('/migration', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['schemaName' => 'Library']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/201-response-header.txt',
            $response, ['Location']
        );
    }

    public function testPostMigrationSuccess2(): void
    {
        $this->prepare('PUT', '/schema/Plain', ['mode' => 'auto']);
        $response = $this->runPostRequest('/migration', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['schemaName' => 'Plain']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/204-response-header.txt',
            $response
        );
    }

    public function testPostMigrationFailure400(): void
    {
        $response = $this->runPostRequest('/migration', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', []);
        $this->assertIsProblemResponse($response, 400);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/400-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationFailure401(): void
    {
        $response = $this->runPostRequest('/migration', 'tokenDoesNotExist', ['schemaName' => 'Library']);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationFailure403(): void
    {
        $response = $this->runPostRequest('/migration', 'secret-token:CyaKxnk96PsdwFZnSfUK8a', ['schemaName' => 'Library']);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPostMigrationFailure404(): void
    {
        $response = $this->runPostRequest('/migration', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['schemaName' => 'DoesNotExist']);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/post-migration/404-response-body.json',
            $response,
            true,
            []
        );
    }
}
