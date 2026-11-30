<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class PostUserRoleTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    public function testAssignRole(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::ASSIGN_TARGET_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);
        $body = $this->getBody($response);
        $this->assertSame('RoleAssignment', $body['type']);
        $this->assertSame('admin', $body['role']);
        $this->assertSame('api:user:'.self::ADMIN_ID, $body['issuer']);
        $this->assertNotFalse(strtotime($body['assigned']));

        $roles = $this->getRolesOfUser(self::ASSIGN_TARGET_ID);
        $this->assertSame(['admin'], $this->getRoleNames($roles));
        $this->assertSame('api:user:'.self::ADMIN_ID, $roles[0]['issuer']);
    }

    public function testAssignedRoleTakesEffectImmediately(): void
    {
        $user = $this->registerUser('roles-effect');
        // no role yet, so no capabilities can be requested
        $response = $this->runPostRequest('/token', null, ['type' => 'Token', 'uniqueUserIdentifier' => $user['email'], 'password' => '1234', 'capabilities' => ['role.assign']]);
        $this->assertSame(403, $response->getStatusCode());

        $assign = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);
        $this->assertSame(201, $assign->getStatusCode());

        $token = $this->createTokenWithCapabilities($user['email'], ['role.assign']);
        $this->assertSame(200, $this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token)->getStatusCode());
        $meBody = $this->getBody($this->runGetRequest('/me', $user['token']));
        $this->assertSame(['admin'], $this->getRoleNames($meBody['roles']));
        $this->assertSame(['*'], $meBody['capabilities']);
    }

    public function testAssigningTheSameRoleTwiceReplacesTheAssignment(): void
    {
        $user = $this->registerUser('roles-twice');
        $path = sprintf('/user/%s/roles', $user['id']);

        $first = $this->runPostRequest($path, self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);
        $second = $this->runPostRequest($path, self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertSame(201, $first->getStatusCode());
        $this->assertSame(201, $second->getStatusCode());
        $roles = $this->getRolesOfUser($user['id']);
        $this->assertCount(1, $roles);
        $this->assertSame($this->getBody($second)['assigned'], $roles[0]['assigned']);
    }

    public function testRoleOfAnotherIssuerIsKept(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::OTHER_ISSUER_TARGET_ID),
            self::ADMIN_TOKEN,
            ['type' => 'RoleAssignment', 'role' => 'admin']
        );

        $this->assertSame(201, $response->getStatusCode());
        $roles = $this->getRolesOfUser(self::OTHER_ISSUER_TARGET_ID);
        $this->assertSame(['admin', 'admin'], $this->getRoleNames($roles));
        $this->assertSame(['cli', 'api:user:'.self::ADMIN_ID], array_column($roles, 'issuer'));
    }

    public function testUndefinedRoleIsRejected(): void
    {
        $user = $this->registerUser('roles-undefined');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'doesNotExist']);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testAnonymousUserCanNotBeAssignedRoles(): void
    {
        $response = $this->runPostRequest(sprintf('/user/%s/roles', self::ANONYMOUS_USER_ID), self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame([], $this->getRolesOfUser(self::ANONYMOUS_USER_ID));
    }

    public function testUnknownUserIsNotFound(): void
    {
        $response = $this->runPostRequest('/user/02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx/roles', self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testElementWhichIsNoUserIsNotFound(): void
    {
        $response = $this->runPostRequest(sprintf('/user/%s/roles', self::ADMIN_TOKEN_ID), self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 404);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('malformedBodies')]
    public function testMalformedBodiesAreRejected(array $body): void
    {
        $user = $this->registerUser('roles-malformed');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, $body);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'without type' => [['role' => 'admin']];
        yield 'wrong type' => [['type' => 'Role', 'role' => 'admin']];
        yield 'without role' => [['type' => 'RoleAssignment']];
        yield 'role is not a string' => [['type' => 'RoleAssignment', 'role' => 1]];
        yield 'role is a list' => [['type' => 'RoleAssignment', 'role' => ['admin']]];
    }

    public function testTokenWithoutCapabilityIsForbiddenEvenForAdmin(): void
    {
        $user = $this->registerUser('roles-no-capability');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_NO_CAPABILITY_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 403);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testTokenWithCapabilityOfUserWithoutRoleIsForbidden(): void
    {
        $user = $this->registerUser('roles-plain');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::PLAIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 403);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testUsersCanNotAssignRolesToThemselvesWithoutTheCapability(): void
    {
        $user = $this->registerUser('roles-self');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), $user['token'], ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 403);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testAnonymousUserIsForbidden(): void
    {
        $user = $this->registerUser('roles-anonymous');

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), null, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertIsProblemResponse($response, 403);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testAdminCanHandOutTheAdminRoleWhichInTurnCanAssignRoles(): void
    {
        $newAdmin = $this->registerUser('roles-new-admin');
        $target = $this->registerUser('roles-new-admin-target');
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $newAdmin['id']), self::ADMIN_TOKEN, ['type' => 'RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $newAdminToken = $this->createTokenWithCapabilities($newAdmin['email'], ['role.assign']);

        $response = $this->runPostRequest(sprintf('/user/%s/roles', $target['id']), $newAdminToken, ['type' => 'RoleAssignment', 'role' => 'admin']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('api:user:'.$newAdmin['id'], $this->getBody($response)['issuer']);
        $this->assertSame(['admin'], $this->getRoleNames($this->getRolesOfUser($target['id'])));
    }
}
