<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDifferentConfiguration1\User;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * Roles of this configuration: `admin` (`*`), `role-manager` (`role.assign`) and `indexer` (`index.manage`).
 *
 * Users with `role.assign` can only assign and remove roles whose capabilities they hold themselves.
 */
class UserRolesTest extends BaseRequestTestCase
{
    /** has the role role-manager; the token carries the capability role.assign */
    private const string MANAGER_EMAIL = 'manager@roles.user.endpoint.localhost.dev';
    private const string MANAGER_ID = '02IiNr0GPDtGWmcA051p1G3A0cY42hxkeR7KV';
    private const string MANAGER_TOKEN = 'secret-token:hjcmA8cMI7x6Q9dEkZ334k';
    /** has the role admin; the token carries the capability role.assign */
    private const string ADMIN_ID = '02IiNr0GPDtGWj0ND8tzBin5iLwibNVGtjWWU';
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';
    /** has the role indexer */
    private const string ESCALATION_TARGET_ID = '02IiNr0GPDtGX0eaqmnQCNux4nNDtPGLqG0Ve';
    /** has no roles */
    private const string MANAGER_TARGET_ID = '02IiNr0GPDtGX1f8KzwwxZ3qs9CzBXBs9BsBy';

    /**
     * @return list<string>
     */
    private function getRoleNames(string $userId): array
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', $userId), self::ADMIN_TOKEN);
        $this->assertSame(200, $response->getStatusCode());

        return array_map(static fn (array $assignment): string => $assignment['role'], $this->getBody($response)['roles']);
    }

    public function testManagerIsOnlyAllowedToUseTheCapabilityItHolds(): void
    {
        $meBody = $this->getBody($this->runGetRequest('/me', self::MANAGER_TOKEN));

        $this->assertSame(['role-manager'], array_map(static fn (array $assignment): string => $assignment['role'], $meBody['roles']));
        $this->assertSame(['role.assign'], $meBody['capabilities']);
    }

    public function testManagerCanAssignAndRemoveRolesWhichItHoldsTheCapabilitiesOf(): void
    {
        $path = sprintf('/user/%s/roles', self::MANAGER_TARGET_ID);

        $assign = $this->runPostRequest($path, self::MANAGER_TOKEN, ['type' => '_RoleAssignment', 'role' => 'role-manager']);
        $this->assertSame(201, $assign->getStatusCode());
        $this->assertContains('role-manager', $this->getRoleNames(self::MANAGER_TARGET_ID));
        $assignments = $this->getBody($this->runGetRequest($path, self::ADMIN_TOKEN))['roles'];
        $issuers = array_column(array_filter($assignments, static fn (array $assignment): bool => 'role-manager' === $assignment['role']), 'issuer');
        $this->assertSame(['api:user:'.self::MANAGER_ID], array_values($issuers));

        $remove = $this->runDeleteRequest($path.'/role-manager', self::MANAGER_TOKEN);
        $this->assertNoContentResponse($remove);
        $this->assertNotContains('role-manager', $this->getRoleNames(self::MANAGER_TARGET_ID));
    }

    public function testManagerCanNotAssignRolesWithCapabilitiesItDoesNotHold(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::MANAGER_TARGET_ID),
            self::MANAGER_TOKEN,
            ['type' => '_RoleAssignment', 'role' => 'indexer']
        );

        $this->assertIsProblemResponse($response, 403);
        $this->assertNotContains('indexer', $this->getRoleNames(self::MANAGER_TARGET_ID));
    }

    public function testManagerCanNotAssignTheWildcardRole(): void
    {
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::MANAGER_TARGET_ID),
            self::MANAGER_TOKEN,
            ['type' => '_RoleAssignment', 'role' => 'admin']
        );

        $this->assertIsProblemResponse($response, 403);
        $this->assertNotContains('admin', $this->getRoleNames(self::MANAGER_TARGET_ID));
    }

    public function testManagerCanNotRemoveRolesWithCapabilitiesItDoesNotHold(): void
    {
        $response = $this->runDeleteRequest(sprintf('/user/%s/roles/indexer', self::ESCALATION_TARGET_ID), self::MANAGER_TOKEN);

        $this->assertIsProblemResponse($response, 403);
        $this->assertContains('indexer', $this->getRoleNames(self::ESCALATION_TARGET_ID));
    }

    public function testManagerCanNotEscalateItsOwnPrivileges(): void
    {
        foreach (['indexer', 'admin'] as $role) {
            $response = $this->runPostRequest(
                sprintf('/user/%s/roles', self::MANAGER_ID),
                self::MANAGER_TOKEN,
                ['type' => '_RoleAssignment', 'role' => $role]
            );
            $this->assertIsProblemResponse($response, 403);
        }
        $this->assertSame(['role-manager'], $this->getRoleNames(self::MANAGER_ID));
    }

    public function testAdminCanAssignAndRemoveEveryRole(): void
    {
        $path = sprintf('/user/%s/roles', self::MANAGER_TARGET_ID);

        $assign = $this->runPostRequest($path, self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'indexer']);
        $this->assertSame(201, $assign->getStatusCode());
        $this->assertSame(['indexer'], array_values(array_intersect($this->getRoleNames(self::MANAGER_TARGET_ID), ['indexer'])));

        $this->assertNoContentResponse($this->runDeleteRequest($path.'/indexer', self::ADMIN_TOKEN));
        $this->assertNotContains('indexer', $this->getRoleNames(self::MANAGER_TARGET_ID));
    }

    public function testRolesWhichAreNotDefinedInTheConfigurationCanNotBeAssigned(): void
    {
        // `editor` is defined by neither this nor the default configuration
        $response = $this->runPostRequest(
            sprintf('/user/%s/roles', self::MANAGER_TARGET_ID),
            self::ADMIN_TOKEN,
            ['type' => '_RoleAssignment', 'role' => 'editor']
        );

        $this->assertIsProblemResponse($response, 400);
    }

    public function testTokensCanOnlyRequestCapabilitiesTheUserHolds(): void
    {
        $forbidden = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::MANAGER_EMAIL,
            'password' => '1234',
            'capabilities' => ['role.assign', 'index.manage'],
        ]);
        $this->assertIsProblemResponse($forbidden, 403);

        $allowed = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::MANAGER_EMAIL,
            'password' => '1234',
            'capabilities' => ['role.assign'],
        ]);
        $this->assertSame(201, $allowed->getStatusCode());
    }
}
