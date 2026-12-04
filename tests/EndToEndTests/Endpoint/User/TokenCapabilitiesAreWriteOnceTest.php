<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;

/**
 * Tokens are write once, read many: the capabilities are set at issuance and can not be changed afterwards, neither
 * by the owner of the token nor by anyone else.
 */
class TokenCapabilitiesAreWriteOnceTest extends BaseRequestTestCase
{
    use AuditHelperTrait;
    use UserRolesTestTrait;

    /**
     * @return array{token: string, tokenId: string, email: string}
     */
    private function createUserWithRestrictedToken(): array
    {
        $user = $this->registerUser('roles-worm');
        $this->assertSame(201, $this->runPostRequest(sprintf('/user/%s/roles', $user['id']), self::ADMIN_TOKEN, ['type' => '_RoleAssignment', 'role' => 'admin'])->getStatusCode());
        $token = $this->createTokenWithCapabilities($user['email'], ['index.manage']);
        $tokenId = $this->getBody($this->runGetRequest('/token', $token))['id'];

        return ['token' => $token, 'tokenId' => $tokenId, 'email' => $user['email']];
    }

    /**
     * @return list<string>
     */
    private function capabilitiesOf(string $token): array
    {
        return $this->getBody($this->runGetRequest('/token', $token))['data']['capabilities'];
    }

    public function testCapabilitiesAreReadableThroughTheTokenEndpointAndTheElementEndpoint(): void
    {
        $data = $this->createUserWithRestrictedToken();

        $this->assertSame(['index.manage'], $this->capabilitiesOf($data['token']));
        $element = $this->getBody($this->runGetRequest('/'.$data['tokenId'], $data['token']));
        $this->assertSame(['index.manage'], $element['data']['capabilities']);
        $this->assertArrayNotHasKey('hash', $element['data']);
    }

    public function testCapabilitiesCanNotBePatched(): void
    {
        $data = $this->createUserWithRestrictedToken();

        $response = $this->runPatchRequest('/'.$data['tokenId'], $data['token'], ['capabilities' => ['role.assign']]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(['index.manage'], $this->capabilitiesOf($data['token']));
    }

    public function testCapabilitiesCanNotBeRemovedByPatching(): void
    {
        $data = $this->createUserWithRestrictedToken();

        $response = $this->runPatchRequest('/'.$data['tokenId'], $data['token'], ['capabilities' => null]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(['index.manage'], $this->capabilitiesOf($data['token']));
    }

    public function testCapabilitiesCanNotBeReplaced(): void
    {
        $data = $this->createUserWithRestrictedToken();

        $response = $this->runPutRequest('/'.$data['tokenId'], $data['token'], ['capabilities' => ['role.assign']]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(['index.manage'], $this->capabilitiesOf($data['token']));
    }

    public function testReplacingATokenKeepsItsCapabilities(): void
    {
        $data = $this->createUserWithRestrictedToken();

        $this->runPutRequest('/'.$data['tokenId'], $data['token'], ['name' => 'renamed']);

        $this->assertSame(['index.manage'], $this->capabilitiesOf($data['token']));
        $this->assertSame(200, $this->runGetRequest('/token', $data['token'])->getStatusCode());
    }

    public function testCapabilitiesCanNotBeSetWhileCreatingTokenNodes(): void
    {
        $user = $this->registerUser('roles-worm-create');

        $response = $this->runPostRequest('/', $user['token'], ['type' => 'Token', 'data' => ['name' => 'x', 'capabilities' => ['index.manage']]]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testTokensOfUsersWithoutCapabilitiesCanNotGainSome(): void
    {
        $user = $this->registerUser('roles-worm-none');
        $tokenId = $this->getBody($this->runGetRequest('/token', $user['token']))['id'];

        $response = $this->runPatchRequest('/'.$tokenId, $user['token'], ['capabilities' => ['index.manage']]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertSame([], $this->capabilitiesOf($user['token']));
    }
}
