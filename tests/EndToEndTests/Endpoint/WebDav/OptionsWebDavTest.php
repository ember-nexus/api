<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `OPTIONS` neither looks at the token nor at the path, so these tests need no elements.
 */
class OptionsWebDavTest extends BaseWebDavTestCase
{
    private const string ALLOW = 'COPY, DELETE, GET, HEAD, LOCK, MKCOL, MOVE, OPTIONS, PROPFIND, PROPPATCH, PUT, UNLOCK';
    private const string PATH = '/webdav/02IiNr0GQ0YXwRhzkqqZ1fADcu61xsjK8F9KK/missing.txt';

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function authorizationProvider(): array
    {
        return [
            'anonymous' => [[]],
            'unknown token' => [['Authorization' => 'Bearer secret-token:thisTokenDoesNotExist']],
            'other scheme' => [['Authorization' => 'Basic dXNlcjpwYXNzd29yZA==']],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('authorizationProvider')]
    public function testOptionsDoesNotLookAtTheToken(array $headers): void
    {
        $response = $this->runOptionsRequest(self::PATH, null, $headers);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
        $this->assertSame(self::ALLOW, $response->getHeaderLine('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function prefixProvider(): array
    {
        return [
            'without slash' => ['/webdav'],
            'with slash' => ['/webdav/'],
        ];
    }

    #[DataProvider('prefixProvider')]
    public function testPrefixOnlySupportsOptions(string $uri): void
    {
        $response = $this->runOptionsRequest($uri, null);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
        $this->assertSame('OPTIONS', $response->getHeaderLine('Allow'));

        $propfind = $this->runRequest('PROPFIND', $uri, null, headers: ['Depth' => '0']);
        $this->assertIsProblemResponse($propfind, 405);
        $this->assertSame('OPTIONS', $propfind->getHeaderLine('Allow'));
    }

    public function testPreflightIsNoWebDavAnswer(): void
    {
        $response = $this->runOptionsRequest(self::PATH, null, ['Origin' => 'https://example.com', 'Access-Control-Request-Method' => 'PROPFIND']);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('DAV'));
        $this->assertStringContainsString('PROPFIND', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('Depth', $response->getHeaderLine('Access-Control-Allow-Headers'));
    }
}
