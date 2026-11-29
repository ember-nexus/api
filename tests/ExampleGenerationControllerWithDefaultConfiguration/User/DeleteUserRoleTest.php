<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class DeleteUserRoleTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability role.assign */
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';
    /** same user, but the token does not carry any capability */
    private const string ADMIN_NO_CAPABILITY_TOKEN = 'secret-token:CyaKxnk96PsdwFZnSfUK8a';
    private const string REMOVE_TARGET_ID = '02IiNr0GPDtGWz5JIG494t1x2e12B1KJ5T5YC';
    private const string UNKNOWN_USER_ID = '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx';

    public function testDeleteUserRoleSuccess(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::REMOVE_TARGET_ID), self::ADMIN_TOKEN);
        $this->assertNoContentResponse($response);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/delete-user-role/204-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
    }

    public function testDeleteUserRoleFailure401(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::REMOVE_TARGET_ID), 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/delete-user-role/401-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/delete-user-role/401-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteUserRoleFailure403(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::REMOVE_TARGET_ID), self::ADMIN_NO_CAPABILITY_TOKEN);
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/delete-user-role/403-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/delete-user-role/403-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testDeleteUserRoleFailure404(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::UNKNOWN_USER_ID), self::ADMIN_TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/delete-user-role/404-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/delete-user-role/404-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }
}
