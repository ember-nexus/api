<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PostIndexTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string TOKEN = 'secret-token:PIPeJGUt7c00ENn8a5uDlc';

    // scenario security.grantMatrix: the giver may update the element, but may not hand out access to it (no GOVERN access)
    private const string TOKEN_OF_GIVER_WITHOUT_GOVERN = 'secret-token:lOHkybEOqMVT2BphdkuGLw';
    private const string RECIPIENT = '02IiNr0FNRCkxRCHEPHSxFSGU8CxUAk56rBhy';
    private const string ELEMENT_WITHOUT_GOVERN = '02IiNr0FNRCkzC9et94xtEWJMUnV2HfnzpXUQ';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';

    public function testPostIndexSuccess(): void
    {
        $response = $this->runPostRequest(
            '/',
            self::TOKEN,
            [
                'type' => 'Data',
                'data' => [
                    'hello' => 'world',
                ],
            ]
        );
        $this->assertIsCreatedResponse($response);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/post-index/201-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
    }

    public function testPostIndexError400(): void
    {
        $response = $this->runPostRequest(
            '/',
            self::TOKEN,
            [
                'data' => [
                    'hello' => 'world',
                ],
            ]
        );
        $this->assertIsProblemResponse($response, 400);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/post-index/400-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/post-index/400-response-body.json';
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

    public function testPostIndexError401(): void
    {
        $response = $this->runPostRequest(
            '/',
            'badToken',
            [
                'type' => 'Data',
                'data' => [
                    'hello' => 'world',
                ],
            ]
        );
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/post-index/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/post-index/401-response-body.json';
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

    public function testPostIndexError404(): void
    {
        $response = $this->runPostRequest(
            '/',
            self::TOKEN,
            [
                'type' => 'RELATION',
                'start' => '02IiNr0GOoKiPMM569f95VLLfjRVJ1JriLYcy',
                'end' => self::ELEMENT_WHICH_DOES_NOT_EXIST,
                'data' => [
                    'hello' => 'world',
                ],
            ]
        );
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/post-index/404-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/post-index/404-response-body.json';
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

    public function testPostIndexError403HandingOutAccessWithoutGovernAccess(): void
    {
        $response = $this->runPostRequest(
            '/',
            self::TOKEN_OF_GIVER_WITHOUT_GOVERN,
            [
                'type' => 'HAS_UPDATE_ACCESS',
                'start' => self::RECIPIENT,
                'end' => self::ELEMENT_WITHOUT_GOVERN,
            ]
        );
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/element/post-index/403-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/element/post-index/403-response-body.json';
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
