<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetMeTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    /** token of a user with the role admin */
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';

    public function testGetMeSuccess(): void
    {
        $response = $this->runGetRequest('/me', null);
        $this->assertIsNodeResponse($response, 'User');
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-me/200-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-me/200-response-body.json';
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

    public function testGetMeFailure401(): void
    {
        $response = $this->runGetRequest('/me', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-me/401-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-me/401-response-body.json';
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

    public function testGetMeWithRolesSuccess(): void
    {
        $response = $this->runGetRequest('/me', self::ADMIN_TOKEN);
        $this->assertIsNodeResponse($response, 'User');
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-me/200-roles-response-header.txt';
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-me/200-roles-response-body.json';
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
                // set when the password hash is upgraded during a login, which depends on the order of the tests
                'updatedBy',
            ]
        );
    }
}
