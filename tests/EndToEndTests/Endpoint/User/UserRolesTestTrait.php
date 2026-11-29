<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

/**
 * Users and tokens of the reference dataset scenario `endpoint.user.roles`, see its users' emails for the meaning.
 *
 * @mixin \App\Tests\EndToEndTests\BaseRequestTestCase
 */
trait UserRolesTestTrait
{
    private const string ANONYMOUS_USER_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

    /** user with the role admin (`*`); the token carries the capability role.assign */
    private const string ADMIN_ID = '02IiNr0GPDtGWj0ND8tzBin5iLwibNVGtjWWU';
    private const string ADMIN_EMAIL = 'admin@roles.user.endpoint.localhost.dev';
    private const string ADMIN_TOKEN = 'secret-token:hBMFgFvfpjVlcP7F1EUL3G';
    private const string ADMIN_TOKEN_ID = '02IiNr0GPDtGX3F8sPgnIsptfU7HCRYxlBOLv';
    /** same user, but the token does not carry any capability */
    private const string ADMIN_NO_CAPABILITY_TOKEN = 'secret-token:CyaKxnk96PsdwFZnSfUK8a';
    /** user without roles, whose token claims the capability role.assign */
    private const string PLAIN_ID = '02IiNr0GPDtGWl3s4f6bxZWekeW6Kz6voe8HO';
    private const string PLAIN_EMAIL = 'plain@roles.user.endpoint.localhost.dev';
    private const string PLAIN_TOKEN = 'secret-token:3kRKfU6TfcANiXzHPuOYXE';
    /** user with the role admin, which is removed in a test; the token carries the capability role.assign */
    private const string REVOKED_ID = '02IiNr0GPDtGWoAiIiWMM949acIvbE53LlTme';
    private const string REVOKED_TOKEN = 'secret-token:OIcZkEWkP1o7tvLk4idZjl';
    /** has the roles admin (cli), role-manager (admin) and ghost (cli, role does not exist) */
    private const string LIST_TARGET_ID = '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqn';
    /** has no roles */
    private const string ASSIGN_TARGET_ID = '02IiNr0GPDtGWsLXmxd6pSbP09TJWLEzpDW05';
    /** has the role admin, issued by the cli */
    private const string OTHER_ISSUER_TARGET_ID = '02IiNr0GPDtGWtNj8ooQH8PSPtuMqhMN5lBbL';
    /** has the role admin twice (cli and admin) and the role ghost */
    private const string REMOVE_TARGET_ID = '02IiNr0GPDtGWvRd5LuHUENPINpcStQoyWJsm';

    /**
     * @return list<array{role: string, issuer: string, assigned: string}>
     */
    private function getRolesOfUser(string $userId, string $token = self::ADMIN_TOKEN): array
    {
        $response = $this->runGetRequest(sprintf('/user/%s/roles', $userId), $token);
        $this->assertSame(200, $response->getStatusCode());

        return $this->getBody($response)['roles'];
    }

    /**
     * @param list<array{role: string, issuer: string, assigned: string}> $assignments
     *
     * @return list<string>
     */
    private function getRoleNames(array $assignments): array
    {
        return array_map(static fn (array $assignment): string => $assignment['role'], $assignments);
    }

    /**
     * @param list<string> $capabilities
     */
    private function createTokenWithCapabilities(string $email, array $capabilities, string $password = '1234'): string
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => $email,
            'password' => $password,
            'capabilities' => $capabilities,
        ]);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getBody($response)['token'];
    }
}
