<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\Group;

class GetMeTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:S26Pn61Imv52pWOJ9GuXET';
    private const string INVALID_TOKEN = 'tokenDoesNotExist';

    public function testGetAnonymousMe(): void
    {
        $getAnonymousMeResponse = $this->runGetRequest('/me', null);
        $this->assertIsNodeResponse($getAnonymousMeResponse, 'User');

        $anonymousUserId = $this->getBody($getAnonymousMeResponse)['id'];

        $getAnonymousUserResponse = $this->runGetRequest(sprintf('/%s', $anonymousUserId), null);
        $this->assertIsNodeResponse($getAnonymousUserResponse, 'User');

        $this->assertSame($this->getElementPart($getAnonymousMeResponse), $this->getElementPart($getAnonymousUserResponse));
        $this->assertSame([], $this->getBody($getAnonymousMeResponse)['roles']);
        $this->assertSame([], $this->getBody($getAnonymousMeResponse)['capabilities']);
    }

    public function testGetUserMe(): void
    {
        $getUserMeResponse = $this->runGetRequest('/me', self::TOKEN);
        $this->assertIsNodeResponse($getUserMeResponse, 'User');

        $userId = $this->getBody($getUserMeResponse)['id'];

        $getAnonymousUserResponse = $this->runGetRequest(sprintf('/%s', $userId), self::TOKEN);
        $this->assertIsNodeResponse($getAnonymousUserResponse, 'User');

        $this->assertSame($this->getElementPart($getUserMeResponse), $this->getElementPart($getAnonymousUserResponse));
    }

    /**
     * `/me` additionally returns the roles and capabilities of the user, which are no part of the element.
     *
     * @return array<string, mixed>
     */
    private function getElementPart(\Psr\Http\Message\ResponseInterface $response): array
    {
        $body = $this->getBody($response);
        unset($body['roles'], $body['capabilities']);

        return $body;
    }

    public function testGetUserMeWithInvalidTokenFails(): void
    {
        $response = $this->runGetRequest('/me', self::INVALID_TOKEN);
        $this->assertIsProblemResponse($response, 401);
    }

    #[Group('command')]
    public function testGetAnonymousMeFailsWhenAnonymousUserIsMissing(): void
    {
        $this->withoutAnonymousUser(function (): void {
            $response = $this->runGetRequest('/me', null);
            $this->assertIsProblemResponse($response, 403);
        });
    }
}
