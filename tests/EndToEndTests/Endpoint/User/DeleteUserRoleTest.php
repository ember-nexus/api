<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;
use MongoDB\Client as MongoClient;

class DeleteUserRoleTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    public function testRemoveRoleRemovesAllAssignmentsOfTheRole(): void
    {
        $path = sprintf('/user/%s/roles', self::REMOVE_TARGET_ID);
        $this->assertSame(['admin', 'admin', 'ghost'], $this->getRoleNames($this->getRolesOfUser(self::REMOVE_TARGET_ID)));

        $response = $this->runDeleteRequest($path.'/admin', self::ADMIN_TOKEN);

        $this->assertNoContentResponse($response);
        $this->assertSame(['ghost'], $this->getRoleNames($this->getRolesOfUser(self::REMOVE_TARGET_ID)));

        $second = $this->runDeleteRequest($path.'/admin', self::ADMIN_TOKEN);
        $this->assertIsProblemResponse($second, 404);
    }

    public function testRolesWhichAreNotDefinedAnymoreCanBeRemoved(): void
    {
        $user = $this->registerUser('roles-delete-ghost');
        $this->setRolesInGraph($user['id'], [['role' => 'ghost', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]);
        $this->assertSame(['ghost'], $this->getRoleNames($this->getRolesOfUser($user['id'])));

        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/ghost', $user['id']), self::ADMIN_TOKEN);

        $this->assertNoContentResponse($response);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testRoleWhichIsNotAssignedIsNotFound(): void
    {
        $user = $this->registerUser('roles-delete-missing');

        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', $user['id']), self::ADMIN_TOKEN);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testUnknownUserIsNotFound(): void
    {
        $response = $this->runDeleteRequest('/user/02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx/roles/admin', self::ADMIN_TOKEN);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testElementWhichIsNoUserIsNotFound(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::ADMIN_TOKEN_ID), self::ADMIN_TOKEN);

        $this->assertIsProblemResponse($response, 404);
    }

    public function testTokenWithoutCapabilityIsForbiddenEvenForAdmin(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::LIST_TARGET_ID), self::ADMIN_NO_CAPABILITY_TOKEN);

        $this->assertIsProblemResponse($response, 403);
        $this->assertContains('admin', $this->getRoleNames($this->getRolesOfUser(self::LIST_TARGET_ID)));
    }

    public function testTokenWithCapabilityOfUserWithoutRoleIsForbidden(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::LIST_TARGET_ID), self::PLAIN_TOKEN);

        $this->assertIsProblemResponse($response, 403);
        $this->assertContains('admin', $this->getRoleNames($this->getRolesOfUser(self::LIST_TARGET_ID)));
    }

    public function testAnonymousUserIsForbidden(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::LIST_TARGET_ID), null);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testRemovedRoleTakesEffectImmediatelyForExistingTokens(): void
    {
        $user = $this->registerUser('roles-revoke');
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $token = $this->createTokenWithCapabilities($user['email'], ['role.assign']);
        $this->assertSame(200, $this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token)->getStatusCode());
        $this->assertSame(['*'], $this->getBody($this->runGetRequest('/me', $token))['capabilities']);

        $this->assertNoContentResponse($this->runDeleteRequest(sprintf('/user/%s/roles/admin', $user['id']), self::ADMIN_TOKEN));

        // the token still exists, still claims the capability, but the user does not hold it anymore
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token), 403);
        $this->assertSame(200, $this->runGetRequest('/token', $token)->getStatusCode());
        $meBody = $this->getBody($this->runGetRequest('/me', $token));
        $this->assertSame([], $meBody['roles']);
        $this->assertSame([], $meBody['capabilities']);
    }

    public function testRevokedUserKeepsItsTokenButLosesItsPrivileges(): void
    {
        $this->assertSame(200, $this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), self::REVOKED_TOKEN)->getStatusCode());

        $this->assertNoContentResponse($this->runDeleteRequest(sprintf('/user/%s/roles/admin', self::REVOKED_ID), self::ADMIN_TOKEN));

        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), self::REVOKED_TOKEN), 403);
    }

    public function testUsersCanRemoveTheirOwnAdminRoleAndLockThemselvesOut(): void
    {
        // no lock-out protection in the API, the CLI is the recovery path
        $user = $this->registerUser('roles-lock-out');
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $token = $this->createTokenWithCapabilities($user['email'], ['role.assign']);

        $this->assertNoContentResponse($this->runDeleteRequest(sprintf('/user/%s/roles/admin', $user['id']), $token));

        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token), 403);
    }

    /**
     * Writes assignments straight into the graph, as a test precondition: roles of a configuration which does not
     * define them anymore can not be created through the API.
     *
     * @param list<array{role: string, issuer: string, assigned: string}> $assignments
     */
    private function setRolesInGraph(string $userId, array $assignments): void
    {
        (new MongoClient($_ENV['MONGO_AUTH']))->selectDatabase('ember-nexus')->selectCollection('User')->updateOne(['_id' => $userId], ['$set' => ['_roles' => $assignments]], ['upsert' => true]);
        $this->getCypherClient()->run('MATCH (u:User {id: $id}) SET u._roles = true', ['id' => $userId]);
    }
}
