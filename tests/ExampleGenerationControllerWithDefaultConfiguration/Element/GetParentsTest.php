<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetParentsTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:PIPeJGUt7c00ENn8a5uDlc';
    private const string CHILD_UUID = '02IiNr0GOoKiPMLegJjeNqVMrLPHabnYmR6eX';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';

    public function testGetParentsSuccess(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/parents', self::CHILD_UUID), self::TOKEN);
        $this->assertIsCollectionResponse($response, 1);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/get-parents/200-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/get-parents/200-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response,
            true,
            [
                'createdAt',
                'updatedAt',
            ]
        );
    }

    public function testGetParentsRedirect304(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/parents', self::CHILD_UUID), self::TOKEN);
        $etag = $response->getHeader('ETag');
        $response = $this->runGetRequest(sprintf('/%s/parents', self::CHILD_UUID), self::TOKEN, ['If-None-Match' => $etag]);
        $this->assertNotModifiedResponse($response);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/get-parents/304-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
    }

    public function testGetParentsFailure401(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/parents', self::CHILD_UUID), 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/get-parents/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/get-parents/401-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response,
            true,
            [
                'createdAt',
                'updatedAt',
            ]
        );
    }

    public function testGetParentsFailure404(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/parents', self::ELEMENT_WHICH_DOES_NOT_EXIST), self::TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/get-parents/404-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/get-parents/404-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response,
            true,
            [
                'createdAt',
                'updatedAt',
            ]
        );
    }

    public function testGetParentsFailure404WithIfMatch(): void
    {
        // without access to the element (here: it does not exist), conditional requests answer 404 instead of 412
        $response = $this->runGetRequest(sprintf('/%s/parents', self::ELEMENT_WHICH_DOES_NOT_EXIST), self::TOKEN, ['If-Match' => '"etagDoesNotExist"']);
        $this->assertIsProblemResponse($response, 404);
    }

    public function testGetParentsFailure412(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/parents', self::CHILD_UUID), self::TOKEN, ['If-Match' => '"etagDoesNotExist"']);
        $this->assertIsProblemResponse($response, 412);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/get-parents/412-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/get-parents/412-response-body.json';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response,
            true,
            [
                'createdAt',
                'updatedAt',
            ]
        );
    }
}
