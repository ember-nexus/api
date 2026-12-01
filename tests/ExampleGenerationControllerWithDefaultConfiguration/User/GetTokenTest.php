<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetTokenTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    private const string TOKEN = 'secret-token:7s0vuDVJ1UDH0SErDeaLNe';
    /** token of a user with the role admin, which carries the capability role.assign */
    private const string TOKEN_WITH_CAPABILITIES = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';

    public function testGetTokenSuccess(): void
    {
        $response = $this->runGetRequest('/token', self::TOKEN);
        $this->assertIsNodeResponse($response, 'Token');
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-token/200-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-token/200-response-body.json';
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

    public function testGetTokenFailure401(): void
    {
        $response = $this->runGetRequest('/token', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-token/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-token/401-response-body.json';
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

    public function testGetTokenFailure403(): void
    {
        $response = $this->runGetRequest('/token', null);
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-token/403-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-token/403-response-body.json';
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

    public function testGetTokenWithCapabilitiesSuccess(): void
    {
        $response = $this->runGetRequest('/token', self::TOKEN_WITH_CAPABILITIES);
        $this->assertIsNodeResponse($response, 'Token');
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-token/200-capabilities-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-token/200-capabilities-response-body.json';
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
