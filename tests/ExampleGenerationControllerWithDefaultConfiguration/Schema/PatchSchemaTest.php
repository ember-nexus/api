<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PatchSchemaTest extends BaseRequestTestCase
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

    public function testPatchSchemaSuccess(): void
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPatchRequest('/schema/Library', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['properties' => ['isbn' => ['type' => 'string'], 'year' => null]]);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/204-response-header.txt',
            $response
        );
        $this->assertSame('', (string) $response->getBody(), 'like the writes of elements, without body');
    }

    public function testPatchSchemaFailure400(): void
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPatchRequest('/schema/Library', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'auto']);
        $this->assertIsProblemResponse($response, 400);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/400-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchSchemaFailure401(): void
    {
        $response = $this->runPatchRequest('/schema/Library', 'tokenDoesNotExist', ['mode' => 'auto']);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchSchemaFailure412(): void
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runPatchRequest('/schema/Library', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'auto'], ['If-Match' => '"doesNotMatch"']);
        $this->assertIsProblemResponse($response, 412);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/412-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/412-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchSchemaFailure403(): void
    {
        $response = $this->runPatchRequest('/schema/Library', 'secret-token:CyaKxnk96PsdwFZnSfUK8a', ['mode' => 'auto']);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchSchemaFailure404(): void
    {
        $response = $this->runPatchRequest('/schema/DoesNotExist', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'auto']);
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/404-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPatchSchemaFailure409(): void
    {
        $this->prepare('PUT', '/schema/Library', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        // an element with a value for `year`, which would have to move
        $this->prepare('POST', '/', ['type' => 'Library', 'data' => ['title' => 'Central Library', 'year' => 1901]]);
        $response = $this->runPatchRequest('/schema/Library', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['properties' => ['year' => ['type' => 'integer', 'index' => 'exact', 'storage' => 'document']]]);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/patch-schema/409-response-body.json',
            $response,
            true,
            []
        );
    }
}
