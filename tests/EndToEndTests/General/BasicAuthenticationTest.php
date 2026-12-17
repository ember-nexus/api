<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Basic authentication: the password is the token, the username is ignored. On the WebDAV endpoints (and only there)
 * a `401` carries the challenge, and an anonymous user which is denied gets a `401` instead of a `403` or `404`.
 */
class BasicAuthenticationTest extends BaseRequestTestCase
{
    // token and folder of the scenario `endpoint.webdav.get`, the folder contains the file `hello.txt`
    private const string TOKEN = 'secret-token:WebDavGetScenarioAaaaa';
    private const string ROOT_ID = '02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh';
    private const string ANONYMOUS_TREE_ID = '02IiNr0FNRCky9I53sSBiBgOKbDlNP4zWuVQY';
    private const string CHALLENGE = 'Basic realm="Ember Nexus API", charset="UTF-8"';

    /**
     * @return array<string, string>
     */
    private function basic(string $username, string $password): array
    {
        return ['Authorization' => 'Basic '.base64_encode(sprintf('%s:%s', $username, $password))];
    }

    /**
     * @param array<string, string> $headers
     */
    private function getMeId(array $headers): string
    {
        $response = $this->runGetRequest('/me', null, $headers);
        $this->assertIsNodeResponse($response, 'User');

        return $this->getBody($response)['id'];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function usernameProvider(): array
    {
        return [
            'any username' => ['webdav'],
            'empty username' => [''],
            'email address' => ['user@example.com'],
            'unicode' => ['Jürgen'],
            'token like username' => ['secret-token'],
        ];
    }

    #[DataProvider('usernameProvider')]
    public function testBasicAuthenticationIgnoresTheUsername(string $username): void
    {
        $bearerId = $this->getMeId(['Authorization' => 'Bearer '.self::TOKEN]);

        $this->assertSame($bearerId, $this->getMeId($this->basic($username, self::TOKEN)));
    }

    public function testBasicAuthenticationWorksOnWebDav(): void
    {
        $response = $this->runRequest('GET', sprintf('/webdav/%s/hello.txt', self::ROOT_ID), null, null, $this->basic('webdav', self::TOKEN));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame("Hello from an explicit file.\n", (string) $response->getBody());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidHeaderProvider(): array
    {
        return [
            'unknown password' => [['Authorization' => 'Basic '.base64_encode('x:secret-token:unknown')]],
            'password without prefix' => [['Authorization' => 'Basic '.base64_encode('x:WebDavGetScenarioAaaaa')]],
            'no colon' => [['Authorization' => 'Basic '.base64_encode('webdav')]],
            'token as username' => [['Authorization' => 'Basic '.base64_encode(self::TOKEN)]],
            'no base64' => [['Authorization' => 'Basic !!!']],
            'no credentials' => [['Authorization' => 'Basic']],
            'unknown scheme' => [['Authorization' => 'Digest '.self::TOKEN]],
            'bearer without prefix' => [['Authorization' => 'Bearer WebDavGetScenarioAaaaa']],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('invalidHeaderProvider')]
    public function testInvalidAuthorizationIsRejected(array $headers): void
    {
        $response = $this->runGetRequest('/me', null, $headers);

        $this->assertIsProblemResponse($response, 401);
        // only the WebDAV endpoints challenge: a browser would open a dialog for every 401 of a script
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('invalidHeaderProvider')]
    public function testInvalidAuthorizationOnWebDavIsChallenged(array $headers): void
    {
        $response = $this->runRequest('GET', sprintf('/webdav/%s/hello.txt', self::ROOT_ID), null, null, $headers);

        $this->assertIsProblemResponse($response, 401);
        $this->assertSame([self::CHALLENGE], $response->getHeader('WWW-Authenticate'));
    }

    public function testAnonymousUserWhichIsDeniedOnWebDavIsChallenged(): void
    {
        foreach (['GET', 'HEAD', 'PROPFIND', 'PUT', 'DELETE'] as $method) {
            $response = $this->runRequest($method, sprintf('/webdav/%s/hello.txt', self::ROOT_ID));

            $this->assertSame(401, $response->getStatusCode(), $method);
            $this->assertSame([self::CHALLENGE], $response->getHeader('WWW-Authenticate'), $method);
        }
        $this->assertIsProblemResponse($this->runRequest('GET', sprintf('/webdav/%s/hello.txt', self::ROOT_ID)), 401);
    }

    public function testAnonymousUserWhichCanReadTheRootGetsOrdinaryNotFound(): void
    {
        // folder `webdav` of the anonymous user: a missing file is a 404, clients rely on it before they upload
        $response = $this->runRequest('GET', sprintf('/webdav/%s/does-not-exist.txt', self::ANONYMOUS_TREE_ID));

        $this->assertIsProblemResponse($response, 404);
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
    }

    public function testDeniedUserWhichIsAuthenticatedIsNotChallenged(): void
    {
        // a user without access to the folder, e.g. the owner of another scenario
        $response = $this->runRequest('GET', sprintf('/webdav/%s/hello.txt', self::ROOT_ID), null, null, $this->basic('x', 'secret-token:RRq4WsomBeTH0AAa7Jmi4k'));

        $this->assertContains($response->getStatusCode(), [403, 404]);
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
    }

    public function testAnonymousUserWhichIsDeniedOnOtherEndpointsStaysDenied(): void
    {
        $response = $this->runGetRequest(sprintf('/%s', self::ROOT_ID), null);

        $this->assertIsProblemResponse($response, 404);
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
    }

    public function testOptionsIsNeverChallenged(): void
    {
        $response = $this->runOptionsRequest('/webdav/', null, $this->basic('x', 'wrong'));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
    }
}
