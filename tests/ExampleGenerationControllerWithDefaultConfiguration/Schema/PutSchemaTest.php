<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PutSchemaTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability schema.manage */
    private const string TOKEN = 'secret-token:oP1d1n8nXDUJE8OJBBBnWI';

    public function testPutSchemaSuccess(): void
    {
        $response = $this->runPutRequest('/schema/Magazine', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true], 'year' => ['type' => 'integer'], 'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/201-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/201-response-body.json',
            $response,
            true,
            ['"id":', '"created"', '"updated"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"']
        );
    }

    public function testPutSchemaSuccess2(): void
    {
        $response = $this->runPutRequest('/schema/Magazine', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'strict', 'properties' => ['title' => ['type' => 'string', 'required' => true], 'year' => ['type' => 'integer'], 'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/200-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/200-response-body.json',
            $response,
            true,
            ['"id":', '"created"', '"updated"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"']
        );
    }

    public function testPutSchemaFailure400(): void
    {
        $response = $this->runPutRequest('/schema/Library', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI', ['mode' => 'loose']);
        $this->assertIsProblemResponse($response, 400);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/400-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPutSchemaFailure401(): void
    {
        $response = $this->runPutRequest('/schema/Library', 'tokenDoesNotExist', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true], 'year' => ['type' => 'integer'], 'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testPutSchemaFailure403(): void
    {
        $response = $this->runPutRequest('/schema/Library', 'secret-token:CyaKxnk96PsdwFZnSfUK8a', ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true], 'year' => ['type' => 'integer'], 'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']]], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]]);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/put-schema/403-response-body.json',
            $response,
            true,
            []
        );
    }
}
