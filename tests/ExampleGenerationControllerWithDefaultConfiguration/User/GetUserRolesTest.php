<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetUserRolesTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability role.assign */
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';
    /** same user, but the token does not carry any capability */
    private const string ADMIN_NO_CAPABILITY_TOKEN = 'secret-token:CyaKxnk96PsdwFZnSfUK8a';
    private const string LIST_TARGET_ID = '02IiNr0GPDtGWx14TJz8cytKvUSz9AtawExPM';
    private const string UNKNOWN_USER_ID = '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx';

    public function testGetUserRolesSuccess(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), self::ADMIN_TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-user-roles/200-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-user-roles/200-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response,
            true,
            [
                'assigned',
            ]
        );
    }

    public function testGetUserRolesFailure401(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-user-roles/401-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-user-roles/401-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testGetUserRolesFailure403(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), self::ADMIN_NO_CAPABILITY_TOKEN);
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-user-roles/403-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-user-roles/403-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testGetUserRolesFailure404(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::UNKNOWN_USER_ID), self::ADMIN_TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/get-user-roles/404-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/get-user-roles/404-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }
}
