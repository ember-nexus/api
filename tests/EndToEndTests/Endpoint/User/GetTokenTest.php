<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class GetTokenTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:7s0vuDVJ1UDH0SErDeaLNe';

    public function testGetUserToken(): void
    {
        $tokenResponse = $this->runGetRequest('/token', self::TOKEN);
        $this->assertIsNodeResponse($tokenResponse, 'Token');

        $tokenId = $this->getBody($tokenResponse)['id'];

        $directTokenResponse = $this->runGetRequest(sprintf('/%s', $tokenId), self::TOKEN);
        $this->assertIsNodeResponse($directTokenResponse, 'Token');

        $this->assertSame((string) $tokenResponse->getBody(), (string) $directTokenResponse->getBody());
    }

    public function testTokenWithoutCapabilitiesReturnsEmptyList(): void
    {
        $data = $this->getBody($this->runGetRequest('/token', self::TOKEN))['data'];

        $this->assertArrayHasKey('capabilities', $data, 'the property is not stored for this token, but always returned');
        $this->assertSame([], $data['capabilities']);
    }

    public function testGetAnonymousTokenFails(): void
    {
        $response = $this->runGetRequest('/token', null);
        $this->assertIsProblemResponse($response, 403);
    }

    public function testGetWrongTokenFails(): void
    {
        $response = $this->runGetRequest('/token', 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
    }
}
