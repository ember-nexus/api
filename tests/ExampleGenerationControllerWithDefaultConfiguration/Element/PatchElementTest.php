<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PatchElementTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    // the token reads both nodes of the relation, but has no other access: the relation exists for it, so it may not
    // change or delete it (403), see scenario security.relationAccessMatrix
    private const string TOKEN_WHICH_CAN_ONLY_READ = 'secret-token:XFXbImPnyORfLPqaH7jBUr';
    private const string RELATION_WHICH_CAN_ONLY_BE_READ = '02IiNr0GOoKiPMMBhjxh5W1zmqGtDXJrPewvq';
    private const string TOKEN = 'secret-token:PIPeJGUt7c00ENn8a5uDlc';
    private const string ELEMENT = '02IiNr0GOoKiPMM9fF9OTQ4duR8P2cWSSl0XI';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKjLCfR4NIEdgVrLpaxVcZ7Bq';

    public function testPatchElementSuccess(): void
    {
        $response = $this->runPatchRequest(
            sprintf('/%s', self::ELEMENT),
            self::TOKEN,
            [
                'hello' => 'world',
            ]
        );
        $this->assertNoContentResponse($response);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/204-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
    }

    public function testPatchElementError401(): void
    {
        $response = $this->runPatchRequest(
            sprintf('/%s', self::ELEMENT),
            'badToken',
            [
                'hello' => 'world',
            ]
        );
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/patch-element/401-response-body.json';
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

    public function testPatchElementError404(): void
    {
        $response = $this->runPatchRequest(
            sprintf('/%s', self::ELEMENT_WHICH_DOES_NOT_EXIST),
            self::TOKEN,
            [
                'hello' => 'world',
            ]
        );
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/404-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/patch-element/404-response-body.json';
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

    public function testPatchElementError400ForbiddenProperty(): void
    {
        $response = $this->runPatchRequest(
            sprintf('/%s', self::ELEMENT),
            self::TOKEN,
            [
                'createdAt' => '2020-01-01T00:00:00+00:00',
            ]
        );
        $this->assertIsProblemResponse($response, 400);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/400-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/patch-element/400-response-body.json';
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

    public function testPatchElementError412(): void
    {
        $response = $this->runPatchRequest(
            sprintf('/%s', self::ELEMENT),
            self::TOKEN,
            [
                'hello' => 'world',
            ],
            [
                'If-Match' => '"etagDoesNotExist"',
            ]
        );
        $this->assertIsProblemResponse($response, 412);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/412-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/patch-element/412-response-body.json';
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

    public function testPatchElementError403(): void
    {
        $response = $this->runPatchRequest(sprintf('/%s', self::RELATION_WHICH_CAN_ONLY_BE_READ), self::TOKEN_WHICH_CAN_ONLY_READ, ['hello' => 'world']);
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/patch-element/403-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/patch-element/403-response-body.json';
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
}
