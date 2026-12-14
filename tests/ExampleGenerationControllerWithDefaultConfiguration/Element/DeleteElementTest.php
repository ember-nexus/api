<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class DeleteElementTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    // the token reads both nodes of the relation, but has no other access: the relation exists for it, so it may not
    // change or delete it (403), see scenario security.relationAccessMatrix
    private const string TOKEN_WHICH_CAN_ONLY_READ = 'secret-token:XFXbImPnyORfLPqaH7jBUr';
    private const string RELATION_WHICH_CAN_ONLY_BE_READ = '02IiNr0GOoKiPMMBhjxh5W1zmqGtDXJrPewvq';

    private const string TOKEN = 'secret-token:CevJS3ZkDtJcCdqEhFKqWF';
    private const string ELEMENT = '02IiNr0GOoKiPMLmiVsBdAPtibfrpZE8uLou8';
    private const string NON_EXISTENT_ELEMENT = '02IiNr0G8viOVKjLCfR4NIEdgVrLpaxVcZ7Bq';

    public function testDeleteElementFailure412(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::ELEMENT), self::TOKEN, ['If-Match' => '"etagDoesNotExist"']);
        $this->assertIsProblemResponse($response, 412);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/delete-element/412-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/delete-element/412-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteElementSuccess(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::ELEMENT), self::TOKEN);
        $this->assertNoContentResponse($response);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/delete-element/204-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
    }

    public function testDeleteElementFailure401(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::ELEMENT), 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/delete-element/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/delete-element/401-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteElementFailure404(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::NON_EXISTENT_ELEMENT), self::TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/delete-element/404-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/delete-element/404-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteElementError403(): void
    {
        $response = $this->runDeleteRequest(sprintf('/%s', self::RELATION_WHICH_CAN_ONLY_BE_READ), self::TOKEN_WHICH_CAN_ONLY_READ);
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/delete-element/403-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/delete-element/403-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteElementError409(): void
    {
        $parent = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, ['type' => 'Data']));
        $child = $this->getUuidFromLocation($this->runPostRequest(sprintf('/%s', $parent), self::TOKEN, ['type' => 'Data']));

        $response = $this->runDeleteRequest(sprintf('/%s', $parent), self::TOKEN, ['Prefer' => 'orphans=reject']);
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/element/delete-element/409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/element/delete-element/409-response-body.json',
            $response
        );

        $this->runDeleteRequest(sprintf('/%s', $child), self::TOKEN);
        $this->runDeleteRequest(sprintf('/%s', $parent), self::TOKEN);
    }
}
