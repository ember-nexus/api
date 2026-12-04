<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;

class GetUserRolesTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    public function testListRolesIncludingMetadata(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), self::ADMIN_TOKEN);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);
        $body = $this->getBody($response);
        $this->assertSame('_RoleAssignmentCollection', $body['type']);
        $this->assertCount(3, $body['roles']);
        $this->assertSame(['admin', 'role-manager', 'ghost'], $this->getRoleNames($body['roles']));
        $this->assertSame(['cli', 'api:user:'.self::ADMIN_ID, 'cli'], array_column($body['roles'], 'issuer'));
        $this->assertSame('2026-11-29T21:05:00+00:00', $body['roles'][1]['assigned']);
        foreach ($body['roles'] as $assignment) {
            $this->assertSame(['role', 'issuer', 'assigned'], array_keys($assignment));
        }
        $this->assertSame(['type', 'roles', 'capabilities'], array_keys($body));
        $this->assertContains('*', $body['capabilities'], 'the capabilities which the roles grant, like in GET /me');
    }

    public function testCapabilitiesAreTheSameAsInGetMe(): void
    {
        $roles = $this->getBody($this->runGetRequest(sprintf('/user/%s/roles', self::ADMIN_ID), self::ADMIN_TOKEN));
        $meBody = $this->getBody($this->runGetRequest('/me', self::ADMIN_TOKEN));

        $this->assertSame($meBody['capabilities'], $roles['capabilities']);
    }

    public function testUserWithoutRolesHasAnEmptyList(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), self::ADMIN_TOKEN);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->getBody($response)['roles']);
        $this->assertSame([], $this->getBody($response)['capabilities']);
    }

    public function testRolesOfFreshlyRegisteredUserAreEmpty(): void
    {
        $user = $this->registerUser('roles-list');

        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testTokenWithoutCapabilityIsForbiddenEvenForAdmin(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), self::ADMIN_NO_CAPABILITY_TOKEN);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testTokenWithCapabilityOfUserWithoutRoleIsForbidden(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), self::PLAIN_TOKEN);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testRegisteredUserIsForbidden(): void
    {
        $user = $this->registerUser('roles-list-forbidden');

        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), $user['token']);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testAnonymousUserIsForbidden(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), null);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testInvalidTokenIsUnauthorized(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::LIST_TARGET_ID), 'secret-token:doesNotExist');

        $this->assertIsProblemResponse($response, 401);
    }

    public function testUnknownUserIsNotFound(): void
    {
        $response = $this->runGetRequest('/user/02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx/roles', self::ADMIN_TOKEN);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testElementWhichIsNoUserIsNotFound(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::ADMIN_TOKEN_ID), self::ADMIN_TOKEN);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testRolesOfAnonymousUserAreEmpty(): void
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', self::ANONYMOUS_USER_ID), self::ADMIN_TOKEN);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->getBody($response)['roles']);
    }

    public function testRolesCanNotBeReadThroughTheElementEndpoints(): void
    {
        // the admin owns itself through /me; roles are part of /me, but never of the element's data
        $meBody = $this->runGetRequest('/me', self::ADMIN_TOKEN);
        $this->assertIsNodeResponse($meBody, 'User');
        $this->assertArrayNotHasKey('_roles', $this->getBody($meBody)['data']);
        $this->assertArrayNotHasKey('_passwordHash', $this->getBody($meBody)['data']);
    }
}
