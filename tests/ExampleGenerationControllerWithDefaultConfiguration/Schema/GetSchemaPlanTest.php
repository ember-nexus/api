<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetSchemaPlanTest extends BaseRequestTestCase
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

    public function testGetSchemaPlanSuccess(): void
    {
        $this->prepare('PUT', '/schema/Catalog', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true, 'index' => 'fulltext'], 'year' => ['type' => 'integer', 'index' => 'exact'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $response = $this->runGetRequest('/schema/Catalog/plan', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/200-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/200-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetSchemaPlanFailure401(): void
    {
        $response = $this->runGetRequest('/schema/Catalog/plan', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetSchemaPlanFailure403(): void
    {
        $response = $this->runGetRequest('/schema/Catalog/plan', 'secret-token:CyaKxnk96PsdwFZnSfUK8a');
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/403-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetSchemaPlanFailure404(): void
    {
        $response = $this->runGetRequest('/schema/DoesNotExist/plan', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-plan/404-response-body.json',
            $response,
            true,
            []
        );
    }
}
