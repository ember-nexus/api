<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class PostUserRoleTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability role.assign */
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';
    /** same user, but the token does not carry any capability */
    private const string ADMIN_NO_CAPABILITY_TOKEN = 'secret-token:CyaKxnk96PsdwFZnSfUK8a';
    private const string ASSIGN_TARGET_ID = '02IiNr0GPDtGWy3FOoYmoGq7N1givE2kj3Cwo';
    private const string ANONYMOUS_USER_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';
    private const string UNKNOWN_USER_ID = '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx';

    public function testPostUserRoleSuccess(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ASSIGN_TARGET_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );
        $this->assertSame(201, $response->getStatusCode());
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/201-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/201-response-body.json';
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

    public function testPostUserRoleFailure400UndefinedRole(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ASSIGN_TARGET_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'doesNotExist']
        );
        $this->assertIsProblemResponse($response, 400);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/400-undefined-role-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/400-undefined-role-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testPostUserRoleFailure400AnonymousUser(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ANONYMOUS_USER_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );
        $this->assertIsProblemResponse($response, 400);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/400-anonymous-user-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/400-anonymous-user-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testPostUserRoleFailure401(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ASSIGN_TARGET_ID),
            'tokenDoesNotExist',
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );
        $this->assertIsProblemResponse($response, 401);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/401-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/401-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testPostUserRoleFailure403(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ASSIGN_TARGET_ID),
            self::ADMIN_NO_CAPABILITY_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );
        $this->assertIsProblemResponse($response, 403);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/403-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/403-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }

    public function testPostUserRoleFailure404(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::UNKNOWN_USER_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );
        $this->assertIsProblemResponse($response, 404);
        $documentationHeadersPath = 'tests/Recordings/api-endpoints/user/post-user-role/404-response-header.txt';
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            $documentationHeadersPath,
            $response
        );
        $documentationBodyPath = 'tests/Recordings/api-endpoints/user/post-user-role/404-response-body.json';
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            $documentationBodyPath,
            $response
        );
    }
}
