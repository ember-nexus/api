<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;

/**
 * Role assignments (`_roles` of users) and the capabilities of tokens are only written by the API itself or the CLI,
 * never through the element endpoints, and role assignments can not be read through them either.
 */
class UserRolesAreInternalTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    private function assignAdminRole(string $userId): void
    {
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $userId), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
    }

    public function testRolesAreNotPartOfTheUserElement(): void
    {
        $user = $this->registerUser('roles-internal-read');
        $this->assignAdminRole($user['id']);
        $this->grantInGraph('HAS_READ_ACCESS', self::ADMIN_ID, $user['id']);

        $response = $this->runGetRequest('/'.$user['id'], self::ADMIN_TOKEN);

        $this->assertIsNodeResponse($response, 'User');
        $this->assertArrayNotHasKey('_roles', $this->getBody($response)['data']);
        $this->assertArrayNotHasKey('_passwordHash', $this->getBody($response)['data']);
    }

    public function testRolesAreNotPartOfMe(): void
    {
        $meBody = $this->getBody($this->runGetRequest('/me', self::ADMIN_TOKEN));

        $this->assertArrayNotHasKey('_roles', $meBody['data']);
        $this->assertSame(['admin'], $this->getRoleNames($meBody['roles']));
        $this->assertSame(['*'], $meBody['capabilities']);
    }

    public function testMeOfAnonymousUserHasNoRolesAndCapabilities(): void
    {
        $meBody = $this->getBody($this->runGetRequest('/me', null));

        $this->assertSame([], $meBody['roles']);
        $this->assertSame([], $meBody['capabilities']);
    }

    public function testMeOfUserWithoutRolesHasNoRolesAndCapabilities(): void
    {
        $user = $this->registerUser('roles-internal-me');

        $meBody = $this->getBody($this->runGetRequest('/me', $user['token']));

        $this->assertSame([], $meBody['roles']);
        $this->assertSame([], $meBody['capabilities']);
    }

    public function testMeContainsTheMetadataOfAssignments(): void
    {
        $user = $this->registerUser('roles-internal-me-metadata');
        $this->assignAdminRole($user['id']);

        $meBody = $this->getBody($this->runGetRequest('/me', $user['token']));

        $this->assertCount(1, $meBody['roles']);
        $this->assertSame('admin', $meBody['roles'][0]['role']);
        $this->assertSame('api:user:'.self::ADMIN_ID, $meBody['roles'][0]['issuer']);
        $this->assertNotFalse(strtotime($meBody['roles'][0]['assigned']));
    }

    public function testRolesCanNotBeWrittenWhileCreatingUsers(): void
    {
        $response = $this->runPostRequest('/', self::ADMIN_TOKEN, [
            'type' => 'User',
            'data' => ['name' => 'x', '_roles' => [['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']]],
        ]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testRolesCanNotBePatchedOrReplaced(): void
    {
        $user = $this->registerUser('roles-internal-write');
        $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $user['id']);
        $assignment = [['role' => 'admin', 'issuer' => 'cli', 'assigned' => '2026-11-29T21:00:00+00:00']];

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$user['id'], $user['token'], ['_roles' => $assignment]), 400);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$user['id'], $user['token'], ['name' => 'x', '_roles' => $assignment]), 400);
        $this->assertSame([], $this->getRolesOfUser($user['id']));
    }

    public function testReplacingAUserKeepsItsRoles(): void
    {
        $user = $this->registerUser('roles-internal-put');
        $this->assignAdminRole($user['id']);
        $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $user['id']);

        $response = $this->runPutRequest('/'.$user['id'], $user['token'], ['name' => 'renamed']);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(['admin'], $this->getRoleNames($this->getRolesOfUser($user['id'])));
    }

    public function testRolesDoNotLeakIntoSearch(): void
    {
        $user = $this->registerUser('roles-internal-search');
        $this->assignAdminRole($user['id']);
        $this->grantInGraph('HAS_READ_ACCESS', self::ADMIN_ID, $user['id']);
        $this->grantInGraph('HAS_SEARCH_ACCESS', self::ADMIN_ID, $user['id']);

        $response = $this->runGetRequest('/'.$user['id'], self::ADMIN_TOKEN);

        $this->assertStringNotContainsString('"_roles"', (string) $response->getBody());
        $this->assertStringNotContainsString('api:user:', (string) $response->getBody());
    }
}
