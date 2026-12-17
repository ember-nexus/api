<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * Small copies, which are done within the request; see CronCopyDescendantsTest for queued ones. The sources are
 * fixtures, which copying does not change.
 */
#[Group('test')]
class CopyWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavCopyScenarioAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavCopyReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ2srVZxUTPOqHmc96X8qr76N4NnYN';
    private const string SOURCE = '02IiNr0GQ2srVZypHsYyw4i3Jao7FEaHLH22O';
    private const string FILE = '02IiNr0GQ2srVZyoR4hiFj093yD4eINyuqcsS';

    /**
     * @param array<string, string> $headers
     */
    private function copy(string $uri, ?string $destination, array $headers = [], ?string $token = self::TOKEN): ResponseInterface
    {
        if (null !== $destination) {
            $headers['Destination'] = $destination;
        }

        return $this->runRequest('COPY', $uri, $token, headers: $headers);
    }

    private function createFolder(): string
    {
        return $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'target-'.bin2hex(random_bytes(6)));
    }

    /**
     * @return array<string, mixed>
     */
    private function getElement(string $id): array
    {
        $response = $this->runRequest('GET', sprintf('/%s', $id), self::TOKEN);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->getBody($response);
    }

    /**
     * @return array<string, array<string, mixed>> children of the element by their name
     */
    private function getChildrenByName(string $parentId): array
    {
        $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $parentId), self::TOKEN));
        $children = [];
        foreach ($body['nodes'] as $node) {
            $children[$node['data']['name']] = $node;
        }
        ksort($children);

        return $children;
    }

    public function testCopyFile(): void
    {
        $targetId = $this->createFolder();

        $response = $this->copy($this->webDavPath(self::ROOT, 'source', 'file.txt'), $this->webDavPath($targetId, 'copy.md'));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(sprintf('/webdav/%s/copy.md', $targetId), $response->getHeaderLine('Location'));
        $copy = $this->getChildrenByName($targetId)['copy.md'];
        $this->assertNotSame(self::FILE, $copy['id']);
        $this->assertSame('File', $copy['type']);
        $element = $this->getElement($copy['id']);
        $this->assertSame('blue', $element['data']['color']);
        $this->assertSame('md', $element['file']['extension']);
        $this->assertNotSame($this->getElement(self::FILE)['data']['createdAt'], $element['data']['createdAt']);
        $this->assertFileContent(self::TOKEN, $copy['id'], "Content of file.txt\n");
        $this->assertFileContent(self::TOKEN, self::FILE, "Content of file.txt\n");
        // domain relations are not copied
        $related = $this->getBody($this->runRequest('GET', sprintf('/%s/related', $copy['id']), self::TOKEN));
        $this->assertNotContains('HAS_TAG', array_column($related['relations'], 'type'));
    }

    public function testCopyFolderCopiesWhatWebDavShows(): void
    {
        $targetId = $this->createFolder();

        $response = $this->copy($this->webDavPath(self::ROOT, 'source').'/', $this->webDavPath($targetId, 'copied').'/');

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $folder = $this->getChildrenByName($targetId)['copied'];
        $this->assertSame('copied with the folder', $folder['data']['description']);
        $children = $this->getChildrenByName($folder['id']);
        $this->assertSame(['file.txt', 'implicit-folder', 'implicit.txt', 'sub'], array_keys($children));
        // implicit files and folders become plain ones, without their data
        $this->assertSame('File', $children['implicit.txt']['type']);
        $this->assertSame('Folder', $children['implicit-folder']['type']);
        $this->assertArrayNotHasKey('amount', $children['implicit.txt']['data']);
        $this->assertArrayNotHasKey('amount', $children['implicit-folder']['data']);
        $this->assertFileContent(self::TOKEN, $children['implicit.txt']['id'], "Content of implicit.txt\n");
        $this->assertSame(['child.txt'], array_keys($this->getChildrenByName($children['implicit-folder']['id'])));
        // an element which is owned twice is copied once
        $nested = $this->getChildrenByName($children['sub']['id']);
        $this->assertSame(['file.txt', 'nested.txt'], array_keys($nested));
        $this->assertSame($children['file.txt']['id'], $nested['file.txt']['id']);
        $this->assertNotSame(self::FILE, $nested['file.txt']['id']);
        $this->assertFileContent(self::TOKEN, $nested['nested.txt']['id'], "Content of nested.txt\n");
        // custom properties of `OWNS` relations inside the folder are kept
        $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $folder['id']), self::TOKEN));
        $notes = array_column(array_column($body['relations'], 'data'), 'note');
        $this->assertSame(['kept'], $notes);
    }

    public function testCopyFolderWithDepthZero(): void
    {
        $targetId = $this->createFolder();

        $response = $this->copy($this->webDavPath(self::ROOT, 'source'), $this->webDavPath($targetId, 'source'), ['Depth' => '0']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $this->getChildIds(self::TOKEN, $this->getChildrenByName($targetId)['source']['id']));
    }

    public function testCopyOntoExistingFileOnlyReplacesItsContent(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'old.txt', 'old');
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $fileId), self::TOKEN, ['color' => 'red'])->getStatusCode());
        $source = $this->webDavPath(self::ROOT, 'source', 'file.txt');
        $destination = $this->webDavPath($folderId, 'old.txt');

        $this->assertIsProblemResponse($this->copy($source, $destination, ['Overwrite' => 'F']), 412);
        $response = $this->copy($source, $destination);

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$fileId], $this->getChildIds(self::TOKEN, $folderId));
        $element = $this->getElement($fileId);
        $this->assertSame('old.txt', $element['data']['name']);
        $this->assertSame('red', $element['data']['color']);
        $this->assertFileContent(self::TOKEN, $fileId, "Content of file.txt\n");
    }

    public function testElementWithoutFileCanNotReplaceAFile(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'content');
        $this->createChild(self::TOKEN, $folderId, 'File', 'empty.txt');

        $this->assertIsProblemResponse($this->copy($this->webDavPath($folderId, 'empty.txt'), $this->webDavPath($folderId, 'a.txt')), 409);
        $this->assertFileContent(self::TOKEN, $fileId, 'content');
    }

    public function testRefusedRequests(): void
    {
        $folderId = $this->createFolder();
        $subId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'sub');
        $source = $this->webDavPath($folderId, 'sub');
        $destination = $this->webDavPath($folderId, 'copy');

        $this->assertIsProblemResponse($this->copy($source, null), 400);
        $this->assertIsProblemResponse($this->copy($source, $destination, ['Depth' => '1']), 400);
        $this->assertIsProblemResponse($this->copy($source, 'http://elsewhere.example'.$destination), 502);
        $this->assertIsProblemResponse($this->copy($source, $source), 403);
        $this->assertIsProblemResponse($this->copy($this->webDavPath($folderId), $destination), 403);
        $this->assertIsProblemResponse($this->copy($source, $this->webDavPath($folderId, 'missing', 'copy')), 409);
        $this->assertIsProblemResponse($this->copy($source, $this->webDavPath($folderId, 'sub', 'copy')), 409);
        $this->assertIsProblemResponse($this->copy($this->webDavPath($folderId, 'missing'), $destination), 404);
        $this->assertContains($subId, $this->getChildIds(self::TOKEN, $folderId));
    }

    public function testFolderReplacesAndIsReplaced(): void
    {
        $folderId = $this->createFolder();
        $subId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'sub');
        $this->createChildWithFile(self::TOKEN, $subId, 'File', 'a.txt', 'a');
        $otherId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'other');
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'b.txt', 'b');
        $source = $this->webDavPath($folderId, 'sub');

        $this->assertIsProblemResponse($this->copy($source, $this->webDavPath($folderId, 'other'), ['Overwrite' => 'F']), 412);
        $this->assertSame(204, $this->copy($source, $this->webDavPath($folderId, 'other'))->getStatusCode());
        $this->assertElementDoesNotExist(self::TOKEN, $otherId);
        $this->assertSame(200, $this->runRequest('GET', $this->webDavPath($folderId, 'other', 'a.txt'), self::TOKEN)->getStatusCode());

        $this->assertSame(204, $this->copy($source, $this->webDavPath($folderId, 'b.txt'))->getStatusCode());
        $this->assertElementDoesNotExist(self::TOKEN, $fileId);
        $this->assertSame(200, $this->runRequest('GET', $this->webDavPath($folderId, 'b.txt', 'a.txt'), self::TOKEN)->getStatusCode());
        $this->assertSame(['b.txt', 'other', 'sub'], array_keys($this->getChildrenByName($folderId)));
    }

    public function testDestinationFolderWithOtherOwnersIsOnlyRemovedFromThisOne(): void
    {
        $folderId = $this->createFolder();
        $elsewhereId = $this->createFolder();
        $sharedId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'shared');
        $keptId = $this->createChildWithFile(self::TOKEN, $sharedId, 'File', 'kept.txt', 'kept');
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'OWNS', 'start' => $elsewhereId, 'end' => $sharedId]));
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'a');

        $response = $this->copy($this->webDavPath($folderId, 'a.txt'), $this->webDavPath($folderId, 'shared'));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$sharedId], $this->getChildIds(self::TOKEN, $elsewhereId));
        $this->assertSame([$keptId], $this->getChildIds(self::TOKEN, $sharedId));
        $this->assertNotContains($sharedId, $this->getChildIds(self::TOKEN, $folderId));
    }

    public function testReaderCanOnlyCopyIntoItsOwnFolders(): void
    {
        $source = $this->webDavPath(self::ROOT, 'source', 'file.txt');

        $this->assertIsProblemResponse($this->copy($source, $this->webDavPath(self::ROOT, 'readers-copy.txt'), token: self::READER_TOKEN), 403);

        $readerId = $this->getBody($this->runRequest('GET', '/me', self::READER_TOKEN))['id'];
        $folderId = $this->createFolder();
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'HAS_CREATE_ACCESS', 'start' => $readerId, 'end' => $folderId]));
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'HAS_READ_ACCESS', 'start' => $readerId, 'end' => $folderId]));
        $this->assertSame(201, $this->copy($source, $this->webDavPath($folderId, 'copy.txt'), token: self::READER_TOKEN)->getStatusCode());
    }

    public function testLockedDestinationNeedsItsToken(): void
    {
        $folderId = $this->createFolder();
        $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $response = $this->runUploadRequest('LOCK', $this->webDavPath($folderId), $body, self::TOKEN, ['Content-Type' => 'application/xml; charset=utf-8']);
        $token = $response->getHeaderLine('Lock-Token');
        $source = $this->webDavPath(self::ROOT, 'source', 'file.txt');
        $destination = $this->webDavPath($folderId, 'copy.txt');

        $this->assertIsProblemResponse($this->copy($source, $destination), 423);
        $this->assertSame(201, $this->copy($source, $destination, ['If' => sprintf('(%s)', $token)])->getStatusCode());
    }

    public function testOptionsAnnouncesCopy(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT, 'anything'), self::TOKEN);

        $this->assertStringContainsString('COPY', $response->getHeaderLine('Allow'));
    }
}
