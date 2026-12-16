<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('test')]
class GetWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavGetScenarioAaaaa';
    private const string ROOT = '02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh';

    /**
     * @return array<string, array{list<string>, string, string}>
     */
    public static function provideFiles(): array
    {
        return [
            'explicit file' => [['hello.txt'], '02IiNr0FNRCkxTmnN7SIiagQdzeJWVT5V8XJq', "Hello from an explicit file.\n"],
            'explicit file with an extension besides its name' => [['report'], '02IiNr0FNRCkxUpOrp3fStXCct7lQ33RjOEUQ', "The report.\n"],
            'name with unicode and reserved characters of URLs' => [['Grüße & Co 100% #1.txt'], '02IiNr0FNRCkxVqckYBPxQYktgYFh9KFMXMXe', "Grüße!\n"],
            'implicit file' => [['implicit.txt'], '02IiNr0FNRCkxXva633MwSANZTMntolGgRhkU', "Hello from an implicit file.\n"],
            'file in an implicit folder' => [['implicit-folder', 'child.txt'], '02IiNr0FNRCkxZzl93d6mvqYGYlnDuyLOSRcF', "Child of an implicit folder.\n"],
        ];
    }

    /**
     * @param list<string> $segments
     */
    #[DataProvider('provideFiles')]
    public function testGetFile(array $segments, string $elementId, string $content): void
    {
        $response = $this->runGetRequest($this->webDavPath(self::ROOT, ...$segments), self::TOKEN);

        $this->assertIsBinaryStreamResponse($response, 'text/plain');
        $this->assertSame($content, (string) $response->getBody());
        $this->assertSame((string) strlen($content), $response->getHeaderLine('Content-Length'));
        $this->assertNotEmpty($response->getHeaderLine('Last-Modified'));
        $this->assertFileContent(self::TOKEN, $elementId, $content);
        $this->assertSame(
            $this->runRequest('GET', sprintf('/%s/file', $elementId), self::TOKEN)->getHeaderLine('ETag'),
            $response->getHeaderLine('ETag')
        );
    }

    /**
     * The same URL is a 200, a 404 or a 401 depending on the token, so every response to GET and HEAD says so.
     */
    public function testResponsesVaryByAuthorization(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $missing = $this->webDavPath(self::ROOT, 'does-not-exist.txt');

        foreach (['GET', 'HEAD'] as $method) {
            foreach ([[$uri, self::TOKEN, 200], [$missing, self::TOKEN, 404], [$uri, 'thisTokenDoesNotExist', 401]] as [$path, $token, $status]) {
                $response = $this->runRequest($method, $path, $token);

                $this->assertSame($status, $response->getStatusCode());
                $this->assertContains('Authorization', array_map('trim', explode(',', $response->getHeaderLine('Vary'))), $method.' '.$status);
            }
        }
    }

    public function testNotModifiedResponseVariesByAuthorizationLikeTheFile(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $etag = $this->runRequest('GET', $uri, self::TOKEN)->getHeaderLine('ETag');

        $response = $this->runRequest('GET', $uri, self::TOKEN, headers: ['If-None-Match' => $etag]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertContains('Authorization', array_map('trim', explode(',', $response->getHeaderLine('Vary'))));
    }

    public function testGetWithNormalizationFormDecomposedName(): void
    {
        $response = $this->runRequest('GET', $this->webDavPath(self::ROOT, "Gru\u{308}ße & Co 100% #1.txt"), self::TOKEN);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testGetRange(): void
    {
        $response = $this->runRequest('GET', $this->webDavPath(self::ROOT, 'hello.txt'), self::TOKEN, headers: ['Range' => 'bytes=0-4']);

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('Hello', (string) $response->getBody());
    }

    public function testGetIfNoneMatch(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $etag = $this->runRequest('GET', $uri, self::TOKEN)->getHeaderLine('ETag');

        $this->assertNotModifiedResponse($this->runRequest('GET', $uri, self::TOKEN, headers: ['If-None-Match' => $etag]));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function provideCollections(): array
    {
        return [
            'root' => [[]],
            'folder' => [['folder']],
            'folder with trailing slash' => [['folder', '']],
            'implicit folder' => [['implicit-folder']],
        ];
    }

    /**
     * @param list<string> $segments
     */
    #[DataProvider('provideCollections')]
    public function testGetCollection(array $segments): void
    {
        $response = $this->runRequest('GET', $this->webDavPath(self::ROOT, ...$segments), self::TOKEN);

        $this->assertIsProblemResponse($response, 405);
        $this->assertSame('DELETE, OPTIONS', $response->getHeaderLine('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMissingFiles(): array
    {
        return [
            'unknown name' => ['unknown.txt'],
            'element without file which owns none' => ['invisible'],
            'file element without binary' => ['empty-element.txt'],
        ];
    }

    #[DataProvider('provideMissingFiles')]
    public function testGetMissingFile(string $name): void
    {
        $this->assertIsProblemResponse($this->runRequest('GET', $this->webDavPath(self::ROOT, $name), self::TOKEN), 404);
    }

    public function testGetOfOtherUser(): void
    {
        $response = $this->runRequest('GET', $this->webDavPath(self::ROOT, 'hello.txt'), 'secret-token:WebDavHeadScenarioAaaa');

        $this->assertIsProblemResponse($response, 404);
    }

    public function testOptions(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT, 'hello.txt'), null);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('COPY, DELETE, GET, HEAD, LOCK, MKCOL, MOVE, OPTIONS, PROPFIND, PROPPATCH, PUT, UNLOCK', $response->getHeaderLine('Allow'));
        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
    }
}
