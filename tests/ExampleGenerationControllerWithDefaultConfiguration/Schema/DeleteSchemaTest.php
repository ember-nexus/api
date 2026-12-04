<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class DeleteSchemaTest extends BaseRequestTestCase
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

    public function testDeleteSchemaSuccess(): void
    {
        $this->prepare('PUT', '/schema/Archive', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runDeleteRequest('/schema/Archive', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/204-response-header.txt',
            $response
        );
    }

    public function testDeleteSchemaFailure401(): void
    {
        $response = $this->runDeleteRequest('/schema/Archive', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testDeleteSchemaFailure412(): void
    {
        $this->prepare('PUT', '/schema/Archive', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runDeleteRequest('/schema/Archive', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['If-Match' => '"doesNotMatch"']);
        $this->assertIsProblemResponse($response, 412);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/412-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/412-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testDeleteSchemaFailure403(): void
    {
        $response = $this->runDeleteRequest('/schema/Archive', 'secret-token:CyaKxnk96PsdwFZnSfUK8a');
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testDeleteSchemaFailure404(): void
    {
        $response = $this->runDeleteRequest('/schema/DoesNotExist', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/delete-schema/404-response-body.json',
            $response,
            true,
            []
        );
    }
}
