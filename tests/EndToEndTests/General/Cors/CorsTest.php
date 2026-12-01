<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General\Cors;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The default configuration does not define `cors.allowedOrigins`, i.e. the origin of the request is sent back
 * (parrot mode). Only read-only scenarios are used, so that the test can run next to all others.
 */
class CorsTest extends BaseRequestTestCase
{
    private const string ORIGIN = 'https://app.example.com';
    private const string TOKEN = 'secret-token:1nc1pFdBO2QLYRMMvULgtQ';
    private const string ID = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';

    /**
     * @return list<string>
     */
    private function getHeaderList(ResponseInterface $response, string $name): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $response->getHeaderLine($name)))));
    }

    private function runPreflight(string $uri, string $method): ResponseInterface
    {
        return $this->runOptionsRequest($uri, null, [
            'Origin' => self::ORIGIN,
            'Access-Control-Request-Method' => $method,
            'Access-Control-Request-Headers' => 'authorization',
        ]);
    }

    public function testOriginOfRequestIsSentBack(): void
    {
        $response = $this->runGetRequest('/.well-known/security.txt', null, ['Origin' => self::ORIGIN]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([self::ORIGIN], $response->getHeader('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $this->getHeaderList($response, 'Vary'));
    }

    public function testRequestsWithoutOriginGetWildcard(): void
    {
        $response = $this->runGetRequest('/.well-known/security.txt', null);

        $this->assertSame(['*'], $response->getHeader('Access-Control-Allow-Origin'));
    }

    public function testCredentialsAreNeverAllowed(): void
    {
        $response = $this->runGetRequest('/.well-known/security.txt', null, ['Origin' => self::ORIGIN]);
        $preflight = $this->runPreflight('/me', 'GET');

        $this->assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
        $this->assertFalse($preflight->hasHeader('Access-Control-Allow-Credentials'));
    }

    public function testPreflightIsAnsweredWithoutAuthentication(): void
    {
        $response = $this->runPreflight('/me', 'GET');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $this->assertSame([self::ORIGIN], $response->getHeader('Access-Control-Allow-Origin'));
        $this->assertSame(['3600'], $response->getHeader('Access-Control-Max-Age'));
    }

    public function testHeadersAreNeverWildcards(): void
    {
        foreach ([['/me', 'GET'], [sprintf('/%s', self::ID), 'PUT'], [sprintf('/%s/file', self::ID), 'GET']] as [$uri, $method]) {
            $response = $this->runPreflight($uri, $method);

            $this->assertNotContains('*', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
            $this->assertNotContains('*', $this->getHeaderList($response, 'Access-Control-Expose-Headers'));
        }
    }

    public function testAuthorizationIsExplicitlyAllowed(): void
    {
        // `Access-Control-Allow-Headers: *` does not cover `Authorization`
        $response = $this->runPreflight('/me', 'GET');

        $this->assertContains('Authorization', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        $this->assertContains('Content-Type', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
    }

    public function testPreflightMethodsAreLimitedToTheUrl(): void
    {
        $response = $this->runPreflight('/me', 'GET');

        $this->assertSame(['GET', 'HEAD', 'OPTIONS'], $this->getHeaderList($response, 'Access-Control-Allow-Methods'));
    }

    public function testEtagEndpointsListConditionalHeadersAndExposeEtag(): void
    {
        $response = $this->runPreflight(sprintf('/%s', self::ID), 'GET');

        $this->assertEqualsCanonicalizing(
            ['Authorization', 'Content-Type', 'If-Match', 'If-None-Match', 'Prefer'],
            $this->getHeaderList($response, 'Access-Control-Allow-Headers')
        );
        $this->assertEqualsCanonicalizing(['ETag', 'Preference-Applied'], $this->getHeaderList($response, 'Access-Control-Expose-Headers'));
    }

    public function testEndpointsWithoutEtagDoNotListEtagHeaders(): void
    {
        $response = $this->runPreflight('/me', 'GET');

        $this->assertNotContains('If-Match', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        $this->assertFalse($response->hasHeader('Access-Control-Expose-Headers'));
    }

    public function testPreflightIsResolvedByTheRequestedMethod(): void
    {
        $uri = sprintf('/%s', self::ID);

        $this->assertContains('Location', $this->getHeaderList($this->runPreflight($uri, 'POST'), 'Access-Control-Expose-Headers'));
        $this->assertNotContains('Location', $this->getHeaderList($this->runPreflight($uri, 'GET'), 'Access-Control-Expose-Headers'));
    }

    public function testFileDownloadListsRangeAndDigestHeaders(): void
    {
        $response = $this->runPreflight(sprintf('/%s/file', self::ID), 'GET');

        $this->assertContains('Range', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        $this->assertContains('If-Range', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        foreach (['ETag', 'Content-Range', 'Content-Disposition', 'Accept-Ranges', 'Repr-Digest'] as $header) {
            $this->assertContains($header, $this->getHeaderList($response, 'Access-Control-Expose-Headers'));
        }
        $this->assertNotContains('Upload-Offset', $this->getHeaderList($response, 'Access-Control-Expose-Headers'));
    }

    public function testResumableUploadHeadersAreOnlyListedOnUploadEndpoints(): void
    {
        $uploadId = '02IiNr0G8viOVKjri0qymwYmcK2rclu62pTjX';
        $upload = $this->runPreflight(sprintf('/upload/%s', $uploadId), 'PATCH');
        $element = $this->runPreflight(sprintf('/%s', self::ID), 'GET');

        foreach (['Upload-Offset', 'Upload-Complete', 'Repr-Digest'] as $header) {
            $this->assertContains($header, $this->getHeaderList($upload, 'Access-Control-Allow-Headers'));
            $this->assertNotContains($header, $this->getHeaderList($element, 'Access-Control-Allow-Headers'));
        }
        foreach (['Upload-Offset', 'Upload-Complete', 'Upload-Limit'] as $header) {
            $this->assertContains($header, $this->getHeaderList($upload, 'Access-Control-Expose-Headers'));
            $this->assertNotContains($header, $this->getHeaderList($element, 'Access-Control-Expose-Headers'));
        }
    }

    public function testPreflightOfUnknownUrlListsBaseHeadersOnly(): void
    {
        $response = $this->runPreflight('/this/route/does/not/exist', 'GET');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([self::ORIGIN], $response->getHeader('Access-Control-Allow-Origin'));
        $this->assertSame(['Authorization', 'Content-Type'], $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        $this->assertContains('DELETE', $this->getHeaderList($response, 'Access-Control-Allow-Methods'));
    }

    public function testErrorResponsesCarryCorsHeaders(): void
    {
        $headers = ['Origin' => self::ORIGIN];
        $responses = [
            // route does not match
            $this->runGetRequest('/this/route/does/not/exist', null, $headers),
            // method does not match
            $this->runDeleteRequest('/register', null, $headers),
            // route matches, element does not exist
            $this->runGetRequest('/02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA', self::TOKEN, $headers),
            // route matches, token is invalid
            $this->runGetRequest('/me', 'secret-token:invalid', $headers),
        ];

        foreach ($responses as $response) {
            $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
            $this->assertSame([self::ORIGIN], $response->getHeader('Access-Control-Allow-Origin'));
            $this->assertContains('Origin', $this->getHeaderList($response, 'Vary'));
            $this->assertContains('Authorization', $this->getHeaderList($response, 'Access-Control-Allow-Headers'));
        }
    }
}
