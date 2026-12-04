<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class PostTokenCapabilitiesTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    /**
     * @param array<string, mixed> $additionalBody
     */
    private function requestToken(string $email, array $additionalBody): \Psr\Http\Message\ResponseInterface
    {
        return $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => $email,
            'password' => '1234',
            ...$additionalBody,
        ]);
    }

    /**
     * @return list<string>
     */
    private function getCapabilitiesOfToken(string $token): array
    {
        $response = $this->runGetRequest('/token', $token);
        $this->assertIsNodeResponse($response, 'Token');

        return $this->getBody($response)['data']['capabilities'];
    }

    public function testTokensHaveNoCapabilitiesByDefaultEvenForAdmins(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, []);

        $this->assertSame(201, $response->getStatusCode());
        $token = $this->getBody($response)['token'];
        $this->assertSame([], $this->getCapabilitiesOfToken($token));
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), $token), 403);
        $meBody = $this->getBody($this->runGetRequest('/me', $token));
        $this->assertSame(['*'], $meBody['capabilities']);
    }

    public function testAdminCanRequestNamedCapabilities(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['role.assign', 'index.manage']]);

        $this->assertSame(201, $response->getStatusCode());
        $token = $this->getBody($response)['token'];
        $this->assertSame(['role.assign', 'index.manage'], $this->getCapabilitiesOfToken($token));
        $this->assertSame(200, $this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), $token)->getStatusCode());
    }

    public function testTokenCapabilitiesLimitWhatTheTokenMayDo(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['index.manage']]);

        $this->assertSame(201, $response->getStatusCode());
        $token = $this->getBody($response)['token'];
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), $token), 403);
    }

    public function testDuplicateCapabilitiesAreMerged(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['role.assign', 'role.assign']]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['role.assign'], $this->getCapabilitiesOfToken($this->getBody($response)['token']));
    }

    public function testEmptyCapabilityListIsAllowed(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => []]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([], $this->getCapabilitiesOfToken($this->getBody($response)['token']));
    }

    public function testWildcardCanNotBeRequested(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['*']]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testWildcardCanNotBeRequestedNextToOtherCapabilities(): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['role.assign', '*']]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testPartialWildcardsAndUnknownCapabilitiesAreRejected(): void
    {
        $this->assertIsProblemResponse($this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['index.*']]), 400);
        $this->assertIsProblemResponse($this->requestToken(self::ADMIN_EMAIL, ['capabilities' => ['does.not.exist']]), 400);
    }

    #[DataProvider('malformedCapabilities')]
    public function testMalformedCapabilitiesAreRejected(mixed $capabilities): void
    {
        $response = $this->requestToken(self::ADMIN_EMAIL, ['capabilities' => $capabilities]);

        $this->assertIsProblemResponse($response, 400);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedCapabilities(): iterable
    {
        yield 'string' => ['role.assign'];
        yield 'null' => [null];
        yield 'number' => [1];
        yield 'object' => [['role.assign' => true]];
        yield 'list of numbers' => [[1]];
        yield 'nested list' => [[['role.assign']]];
    }

    public function testCapabilitiesWhichTheUserDoesNotHoldAreForbidden(): void
    {
        $response = $this->requestToken(self::PLAIN_EMAIL, ['capabilities' => ['index.manage']]);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testUserWithoutRolesCanStillCreateTokensWithoutCapabilities(): void
    {
        $response = $this->requestToken(self::PLAIN_EMAIL, []);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([], $this->getCapabilitiesOfToken($this->getBody($response)['token']));
    }

    public function testTokenCapabilitiesCanNotBeSmuggledInThroughData(): void
    {
        $response = $this->requestToken(self::PLAIN_EMAIL, ['data' => ['capabilities' => ['role.assign']]]);

        $this->assertSame(201, $response->getStatusCode());
        $token = $this->getBody($response)['token'];
        $this->assertSame([], $this->getCapabilitiesOfToken($token));
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', self::PLAIN_ID), $token), 403);
    }

    public function testWrongPasswordIsStillUnauthorizedWhenCapabilitiesAreRequested(): void
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::ADMIN_EMAIL,
            'password' => 'wrong',
            'capabilities' => ['role.assign'],
        ]);

        $this->assertIsProblemResponse($response, 401);
    }

    public function testRemovedRoleTakesTheCapabilitiesOfExistingTokensAway(): void
    {
        $user = $this->registerUser('roles-token-lifecycle');
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $token = $this->createTokenWithCapabilities($user['email'], ['role.assign']);
        $this->assertSame(['role.assign'], $this->getCapabilitiesOfToken($token));
        $this->assertSame(204, $this->runDeleteRequest(sprintf('/user/%s/roles/admin', $user['id']), self::ADMIN_TOKEN)->getStatusCode());

        // the capabilities of the token are write once, read many ...
        $this->assertSame(['role.assign'], $this->getCapabilitiesOfToken($token));
        // ... and are still limited by the user's current capabilities
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token), 403);

        // re-assigning the role revives the token
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $this->assertSame(200, $this->runGetRequest(sprintf('/user/%s/roles', $user['id']), $token)->getStatusCode());
    }
}
