<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use GuzzleHttp\Psr7\PumpStream;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

#[Group('test')]
class MkcolWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavMkcolScenarioAaa';
    private const string READER_TOKEN = 'secret-token:WebDavMkcolReaderAaaaa';
    private const string ROOT = '02IiNr0GQ0M8XG6VeTCTCEJhYK1pCYGWMAcQw';

    private function mkcol(string $uri, ?string $token = self::TOKEN): ResponseInterface
    {
        return $this->runRequest('MKCOL', $uri, $token);
    }

    /**
     * @return array<string, mixed>
     */
    private function getElement(string $id): array
    {
        return $this->getBody($this->runRequest('GET', sprintf('/%s', $id), self::TOKEN));
    }

    public function testCreateFolder(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-create');

        $response = $this->mkcol($this->webDavPath($parentId, 'new folder'));

        $this->assertIsCreatedResponse($response);
        $this->assertSame(sprintf('/webdav/%s/new%%20folder/', $parentId), $response->getHeaderLine('Location'));
        $childIds = $this->getChildIds(self::TOKEN, $parentId);
        $this->assertCount(1, $childIds);
        $element = $this->getElement($childIds[0]);
        $this->assertSame('Folder', $element['type']);
        $this->assertSame('new folder', $element['data']['name']);
        // the folder is a collection of the tree and can be used right away
        $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $this->webDavPath($parentId, 'new folder', 'file.txt'), 'x'), false);
        $this->assertSame(207, $this->runRequest('PROPFIND', $this->webDavPath($parentId, 'new folder').'/', self::TOKEN, headers: ['Depth' => '1'])->getStatusCode());
    }

    public function testCreateFolderWithTrailingSlash(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-slash');

        $this->assertIsCreatedResponse($this->mkcol($this->webDavPath($parentId, 'slash').'/'));

        $this->assertCount(1, $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testNameIsNormalized(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-normalize');

        // decomposed characters are stored composed
        $this->assertIsCreatedResponse($this->mkcol($this->webDavPath($parentId, "U\u{308}bersicht 100% #1")));

        $this->assertSame('Übersicht 100% #1', $this->getElement($this->getChildIds(self::TOKEN, $parentId)[0])['data']['name']);
    }

    public function testCreateNestedFolders(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-nested');

        $this->assertIsCreatedResponse($this->mkcol($this->webDavPath($parentId, 'a')));
        $this->assertIsCreatedResponse($this->mkcol($this->webDavPath($parentId, 'a', 'b')));

        $aId = $this->getChildIds(self::TOKEN, $parentId)[0];
        $this->assertCount(1, $this->getChildIds(self::TOKEN, $aId));
    }

    public function testCreateFolderInImplicitFolder(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-implicit');
        $implicitFolderId = $this->createChild(self::TOKEN, $parentId, 'Data', 'implicit-folder');
        $this->createChildWithFile(self::TOKEN, $implicitFolderId, 'File', 'child.txt', 'child');

        $this->assertIsCreatedResponse($this->mkcol($this->webDavPath($parentId, 'implicit-folder', 'added')));

        $this->assertCount(2, $this->getChildIds(self::TOKEN, $implicitFolderId));
    }

    public function testExistingPathIsNotAllowed(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-existing');
        $this->createChild(self::TOKEN, $parentId, 'Folder', 'folder');
        $this->createChildWithFile(self::TOKEN, $parentId, 'File', 'file.txt', 'x');

        $folder = $this->mkcol($this->webDavPath($parentId, 'folder'));
        $this->assertIsProblemResponse($folder, 405);
        $this->assertSame('COPY, DELETE, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, UNLOCK', $folder->getHeaderLine('Allow'));
        $this->assertIsProblemResponse($this->mkcol($this->webDavPath($parentId, 'folder').'/'), 405);
        $file = $this->mkcol($this->webDavPath($parentId, 'file.txt'));
        $this->assertIsProblemResponse($file, 405);
        $this->assertSame('COPY, DELETE, GET, HEAD, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, PUT, UNLOCK', $file->getHeaderLine('Allow'));
        // the root exists as well
        $this->assertIsProblemResponse($this->mkcol(sprintf('/webdav/%s/', $parentId)), 405);
        $this->assertCount(2, $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testParentIsMissing(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-missing-parent');
        $this->createChildWithFile(self::TOKEN, $parentId, 'File', 'file.txt', 'x');

        $this->assertIsProblemResponse($this->mkcol($this->webDavPath($parentId, 'unknown', 'child')), 409);
        // a file can't be a parent
        $this->assertIsProblemResponse($this->mkcol($this->webDavPath($parentId, 'file.txt', 'child')), 409);
        // an unknown root
        $this->assertIsProblemResponse($this->mkcol($this->webDavPath('02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh', 'child')), 409);
        $this->assertCount(1, $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testReaderCanNotCreateFolders(): void
    {
        $this->assertIsProblemResponse($this->mkcol($this->webDavPath(self::ROOT, 'forbidden'), self::READER_TOKEN), 403);
        $names = array_map(fn (string $id): mixed => $this->getElement($id)['data']['name'] ?? null, $this->getChildIds(self::TOKEN, self::ROOT));
        $this->assertNotContains('forbidden', $names);
    }

    public function testUnknownTokenIsRejected(): void
    {
        $this->assertIsProblemResponse($this->mkcol($this->webDavPath(self::ROOT, 'unauthorized'), 'thisTokenDoesNotExist'), 401);
    }

    public function testBodyIsRejected(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-body');

        $response = $this->runUploadRequest('MKCOL', $this->webDavPath($parentId, 'with-body'), '<D:mkcol xmlns:D="DAV:"/>', self::TOKEN, ['Content-Type' => 'application/xml']);

        $this->assertIsProblemResponse($response, 415);
        $this->assertSame([], $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testChunkedRequests(): void
    {
        $parentId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'mkcol-chunked');
        // a stream of unknown size is sent with `Transfer-Encoding: chunked`, i.e. without Content-Length
        $chunked = static function (?string $content): PumpStream {
            $pending = $content;

            return new PumpStream(static function () use (&$pending): string|false {
                $chunk = $pending;
                $pending = null;

                return $chunk ?? false;
            });
        };

        $withBody = $this->runUploadRequest('MKCOL', $this->webDavPath($parentId, 'with-body'), $chunked('<D:mkcol xmlns:D="DAV:"/>'), self::TOKEN);
        $this->assertIsProblemResponse($withBody, 415);
        $this->assertSame([], $this->getChildIds(self::TOKEN, $parentId));

        $withoutBody = $this->runUploadRequest('MKCOL', $this->webDavPath($parentId, 'without-body'), $chunked(null), self::TOKEN);
        $this->assertIsCreatedResponse($withoutBody);
        $this->assertCount(1, $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testOptionsAnnouncesMkcol(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT, 'anything'), self::TOKEN);

        $this->assertStringContainsString('MKCOL', $response->getHeaderLine('Allow'));
    }
}
