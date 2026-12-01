<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetSchemaTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability schema.manage */
    private const string TOKEN = 'secret-token:oP1d1n8nXDUJE8OJBBBnWI';

    public function testGetSchemaSuccess(): void
    {
        $response = $this->runGetRequest('/schema/SavedSearch', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/200-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/200-response-body.json',
            $response,
            true,
            ['"id":', '"createdAt"', '"updatedAt"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"']
        );
    }

    public function testGetSchemaRedirect304(): void
    {
        $response = $this->runGetRequest('/schema/SavedSearch', self::TOKEN);
        $etag = $response->getHeader('ETag');
        $response = $this->runGetRequest('/schema/SavedSearch', self::TOKEN, ['If-None-Match' => $etag]);
        $this->assertNotModifiedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/304-response-header.txt',
            $response
        );
    }

    public function testGetSchemaFailure401(): void
    {
        $response = $this->runGetRequest('/schema/SavedSearch', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/401-response-body.json',
            $response,
            true,
            []
        );
    }

    public function testGetSchemaFailure404(): void
    {
        $response = $this->runGetRequest('/schema/DoesNotExist', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema/404-response-body.json',
            $response,
            true,
            []
        );
    }
}
