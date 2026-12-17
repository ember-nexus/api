<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

#[Group('test')]
class MoveWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavMoveScenarioAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavMoveReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ2MB3djsysHQFuOYLRlOXVKlgbI9I';

    /**
     * @param array<string, string> $headers
     */
    private function move(string $uri, ?string $destination, array $headers = [], ?string $token = self::TOKEN): ResponseInterface
    {
        if (null !== $destination) {
            $headers['Destination'] = $destination;
        }

        return $this->runRequest('MOVE', $uri, $token, headers: $headers);
    }

    private function createFolder(string $parentId = self::ROOT): string
    {
        return $this->createChild(self::TOKEN, $parentId, 'Folder', 'move-'.bin2hex(random_bytes(6)));
    }

    /**
     * @return array<string, mixed>
     */
    private function getElement(string $id, string $token = self::TOKEN): array
    {
        $response = $this->runRequest('GET', sprintf('/%s', $id), $token);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->getBody($response);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function relate(string $type, string $startId, string $endId, array $data = []): string
    {
        $response = $this->runPostRequest('/', self::TOKEN, ['type' => $type, 'start' => $startId, 'end' => $endId, 'data' => (object) $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return list<array<string, mixed>> relations from or to the element
     */
    private function getRelations(string $id): array
    {
        $relations = [];
        foreach (['parents', 'children', 'related'] as $collection) {
            $body = $this->getBody($this->runRequest('GET', sprintf('/%s/%s?pageSize=100', $id, $collection), self::TOKEN));
            foreach ($body['relations'] as $relation) {
                if ($relation['start'] === $id || $relation['end'] === $id) {
                    $relations[$relation['id']] = $relation;
                }
            }
        }

        return array_values($relations);
    }

    /**
     * @return array<string, mixed>
     */
    private function findRelation(string $id, string $type, string $startId, string $endId): array
    {
        $matches = array_values(array_filter(
            $this->getRelations($id),
            static fn (array $relation): bool => $relation['type'] === $type && $relation['start'] === $startId && $relation['end'] === $endId
        ));
        $this->assertCount(1, $matches, sprintf('Expected one %s relation from %s to %s.', $type, $startId, $endId));

        return $matches[0];
    }

    private function getReaderId(): string
    {
        return $this->getBody($this->runRequest('GET', '/me', self::READER_TOKEN))['id'];
    }

    public function testRenameFile(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'content');
        $relationId = $this->findRelation($fileId, 'OWNS', $folderId, $fileId)['id'];

        $response = $this->move($this->webDavPath($folderId, 'a.txt'), $this->webDavPath($folderId, 'new name.md'));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(sprintf('/webdav/%s/new%%20name.md', $folderId), $response->getHeaderLine('Location'));
        $element = $this->getElement($fileId);
        $this->assertSame('new name.md', $element['data']['name']);
        $this->assertSame('md', $element['file']['extension']);
        $this->assertFileContent(self::TOKEN, $fileId, 'content');
        $this->assertSame($relationId, $this->findRelation($fileId, 'OWNS', $folderId, $fileId)['id']);
        $this->assertSame(200, $this->runRequest('GET', $this->webDavPath($folderId, 'new name.md'), self::TOKEN)->getStatusCode());
        $this->assertSame(404, $this->runRequest('GET', $this->webDavPath($folderId, 'a.txt'), self::TOKEN)->getStatusCode());
    }

    public function testMoveKeepsOtherParentsAndRelations(): void
    {
        $sourceId = $this->createFolder();
        $targetId = $this->createFolder();
        $otherId = $this->createFolder();
        $tagId = $this->createChild(self::TOKEN, self::ROOT, 'Tag', 'tag-'.bin2hex(random_bytes(4)));
        $fileId = $this->createChildWithFile(self::TOKEN, $sourceId, 'File', 'a.txt', 'content');
        $previous = $this->findRelation($fileId, 'OWNS', $sourceId, $fileId);
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $previous['id']), self::TOKEN, ['note' => 'kept'])->getStatusCode());
        $this->relate('OWNS', $otherId, $fileId);
        $tagRelationId = $this->relate('HAS_TAG', $fileId, $tagId);

        // timestamps have a resolution of one second, the moved relation has to be created at a later one
        sleep(1);

        // an absolute destination has to name the server which the request is sent to, whatever that is called
        $response = $this->move($this->webDavPath($sourceId, 'a.txt'), rtrim($_ENV['API_DOMAIN'], '/').$this->webDavPath($targetId, 'a.txt'));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $this->getChildIds(self::TOKEN, $sourceId));
        $this->assertSame([$fileId], $this->getChildIds(self::TOKEN, $targetId));
        $this->assertSame([$fileId], $this->getChildIds(self::TOKEN, $otherId));
        $this->assertSame($tagRelationId, $this->findRelation($fileId, 'HAS_TAG', $fileId, $tagId)['id']);
        $relation = $this->findRelation($fileId, 'OWNS', $targetId, $fileId);
        $this->assertNotSame($previous['id'], $relation['id']);
        $this->assertSame('kept', $relation['data']['note']);
        $this->assertNotSame($previous['data']['createdAt'], $relation['data']['createdAt']);
    }

    public function testMoveFolderWithContent(): void
    {
        $sourceId = $this->createFolder();
        $targetId = $this->createFolder();
        $folderId = $this->createChild(self::TOKEN, $sourceId, 'Folder', 'sub');
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'content');

        $response = $this->move($this->webDavPath($sourceId, 'sub').'/', $this->webDavPath($targetId, 'renamed').'/', ['Depth' => 'infinity']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$folderId], $this->getChildIds(self::TOKEN, $targetId));
        $this->assertSame([$fileId], $this->getChildIds(self::TOKEN, $folderId));
        $this->assertSame(200, $this->runRequest('GET', $this->webDavPath($targetId, 'renamed', 'a.txt'), self::TOKEN)->getStatusCode());
    }

    public function testFolderCanNotBeMovedIntoItself(): void
    {
        $parentId = $this->createFolder();
        $folderId = $this->createChild(self::TOKEN, $parentId, 'Folder', 'folder');
        $childId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'child');

        $response = $this->move($this->webDavPath($parentId, 'folder'), $this->webDavPath($parentId, 'folder', 'child', 'folder'));
        $this->assertIsProblemResponse($response, 409);
        $this->assertStringContainsString(sprintf('%s -> %s', $folderId, $childId), $this->getBody($response)['detail']);

        // the loop does not have to be visible in the paths of the request
        $otherId = $this->createFolder();
        $this->relate('OWNS', $otherId, $childId);
        $this->assertIsProblemResponse($this->move($this->webDavPath($parentId, 'folder'), $this->webDavPath($otherId, 'child', 'folder')), 409);
        $this->assertSame([$folderId], $this->getChildIds(self::TOKEN, $parentId));
    }

    public function testExistingDestinations(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'a');
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'b.txt', 'b');
        $this->createChild(self::TOKEN, $folderId, 'Folder', 'one');
        $this->createChild(self::TOKEN, $folderId, 'Folder', 'two');
        $source = $this->webDavPath($folderId, 'a.txt');

        $this->assertIsProblemResponse($this->move($source, $this->webDavPath($folderId, 'b.txt'), ['Overwrite' => 'F']), 412);
        $this->assertIsProblemResponse($this->move($this->webDavPath($folderId, 'one'), $this->webDavPath($folderId, 'two'), ['Overwrite' => 'F']), 412);
        $this->assertIsProblemResponse($this->move($source, $source), 403);
        $this->assertElementExists(self::TOKEN, $fileId);
    }

    public function testFolderReplacesAndIsReplaced(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'a');
        $otherFileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'b.txt', 'b');
        $oneId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'one');
        $twoId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'two');

        // a file onto a folder
        $this->assertSame(204, $this->move($this->webDavPath($folderId, 'a.txt'), $this->webDavPath($folderId, 'one'))->getStatusCode());
        $this->assertElementDoesNotExist(self::TOKEN, $oneId);
        $this->assertFileContent(self::TOKEN, $fileId, 'a');
        $this->assertSame('one', $this->getElement($fileId)['data']['name']);

        // a folder onto a folder
        $threeId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'three');
        $this->assertSame(204, $this->move($this->webDavPath($folderId, 'three'), $this->webDavPath($folderId, 'two'))->getStatusCode());
        $this->assertElementDoesNotExist(self::TOKEN, $twoId);
        $this->assertSame('two', $this->getElement($threeId)['data']['name']);

        // a folder onto a file
        $this->assertSame(204, $this->move($this->webDavPath($folderId, 'two'), $this->webDavPath($folderId, 'b.txt'))->getStatusCode());
        $this->assertElementDoesNotExist(self::TOKEN, $otherFileId);
        $this->assertSame('b.txt', $this->getElement($threeId)['data']['name']);
        $this->assertEqualsCanonicalizing([$fileId, $threeId], $this->getChildIds(self::TOKEN, $folderId));
    }

    public function testDestinationFolderWhichContainsTheSourceIsNotReplaced(): void
    {
        $folderId = $this->createFolder();
        $destinationId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'destination');
        $sourceId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $sourceId, 'File', 'a.txt', 'a');
        $this->relate('OWNS', $destinationId, $fileId);

        $this->assertIsProblemResponse($this->move($this->webDavPath($sourceId, 'a.txt'), $this->webDavPath($folderId, 'destination')), 409);
        $this->assertElementExists(self::TOKEN, $destinationId);
        $this->assertFileContent(self::TOKEN, $fileId, 'a');
    }

    public function testLockedContentOfTheDestinationFolderNeedsItsToken(): void
    {
        $folderId = $this->createFolder();
        $destinationId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'destination');
        $this->createChildWithFile(self::TOKEN, $destinationId, 'File', 'locked.txt', 'locked');
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'a');
        $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $this->assertSame(200, $this->runUploadRequest('LOCK', $this->webDavPath($folderId, 'destination', 'locked.txt'), $body, self::TOKEN, ['Content-Type' => 'application/xml; charset=utf-8'])->getStatusCode());

        $this->assertIsProblemResponse($this->move($this->webDavPath($folderId, 'a.txt'), $this->webDavPath($folderId, 'destination')), 423);
        $this->assertElementExists(self::TOKEN, $destinationId);
    }

    public function testDestinationWhichOwnsTheElementAlready(): void
    {
        $sourceId = $this->createFolder();
        $targetId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $sourceId, 'File', 'a.txt', 'content');
        $relationId = $this->relate('OWNS', $targetId, $fileId);

        $this->assertIsProblemResponse($this->move($this->webDavPath($sourceId, 'a.txt'), $this->webDavPath($targetId, 'a.txt'), ['Overwrite' => 'F']), 412);
        $response = $this->move($this->webDavPath($sourceId, 'a.txt'), $this->webDavPath($targetId, 'a.txt'));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $this->getChildIds(self::TOKEN, $sourceId));
        $this->assertSame($relationId, $this->findRelation($fileId, 'OWNS', $targetId, $fileId)['id']);
    }

    public function testReplacingAFileTakesOverItsRelations(): void
    {
        $folderId = $this->createFolder();
        $otherId = $this->createFolder();
        $tagId = $this->createChild(self::TOKEN, self::ROOT, 'Tag', 'tag-'.bin2hex(random_bytes(4)));
        $oldId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'report.txt', 'old');
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $oldId), self::TOKEN, ['description' => 'old description', 'color' => 'red'])->getStatusCode());
        $this->relate('OWNS', $otherId, $oldId);
        $this->relate('HAS_TAG', $oldId, $tagId, ['weight' => 3]);
        $this->relate('HAS_READ_ACCESS', $this->getReaderId(), $oldId);
        $previousTag = $this->findRelation($oldId, 'HAS_TAG', $oldId, $tagId);
        $previousOwnership = $this->findRelation($oldId, 'OWNS', $folderId, $oldId);
        $newId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'report.tmp', 'new');
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $newId), self::TOKEN, ['color' => 'blue'])->getStatusCode());
        $ownGrantId = $this->relate('HAS_UPDATE_ACCESS', $this->getReaderId(), $newId);

        $response = $this->move($this->webDavPath($folderId, 'report.tmp'), $this->webDavPath($folderId, 'report.txt'));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertElementDoesNotExist(self::TOKEN, $oldId);
        $this->assertFileContent(self::TOKEN, $newId, 'new');
        $element = $this->getElement($newId);
        $this->assertSame('report.txt', $element['data']['name']);
        $this->assertSame('txt', $element['file']['extension']);
        $this->assertSame('old description', $element['data']['description']);
        $this->assertSame('blue', $element['data']['color']);
        $this->assertSame([$newId], $this->getChildIds(self::TOKEN, $folderId));
        $this->assertSame([$newId], $this->getChildIds(self::TOKEN, $otherId));
        foreach ([[$previousTag, $newId, $tagId], [$previousOwnership, $folderId, $newId]] as [$previous, $startId, $endId]) {
            $relation = $this->findRelation($newId, $previous['type'], $startId, $endId);
            $this->assertNotSame($previous['id'], $relation['id']);
            $this->assertSame($previous['data'], $relation['data']);
        }
        $this->assertSame(200, $this->runRequest('GET', sprintf('/%s', $newId), self::READER_TOKEN)->getStatusCode());
        // grants which the moved file had itself stay
        $this->assertSame($ownGrantId, $this->findRelation($newId, 'HAS_UPDATE_ACCESS', $this->getReaderId(), $newId)['id']);
    }

    public function testReplacingAFileRequiresOwnership(): void
    {
        $folderId = $this->createFolder();
        $oldId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'old');
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'b.txt', 'new');
        foreach (['READ', 'CREATE', 'UPDATE', 'DELETE', 'GOVERN'] as $access) {
            $this->relate(sprintf('HAS_%s_ACCESS', $access), $this->getReaderId(), $folderId);
        }

        $response = $this->move($this->webDavPath($folderId, 'b.txt'), $this->webDavPath($folderId, 'a.txt'), token: self::READER_TOKEN);

        $this->assertIsProblemResponse($response, 403);
        $this->assertFileContent(self::TOKEN, $oldId, 'old');
    }

    public function testFileReplacesTheBinaryOfAnImplicitFile(): void
    {
        $folderId = $this->createFolder();
        $dataId = $this->createChildWithFile(self::TOKEN, $folderId, 'Data', 'invoice.pdf', 'old');
        $plainId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'plain.tmp', 'new');

        $response = $this->move($this->webDavPath($folderId, 'plain.tmp'), $this->webDavPath($folderId, 'invoice.pdf'));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFileContent(self::TOKEN, $dataId, 'new');
        $this->assertSame('pdf', $this->getElement($dataId)['file']['extension']);
        $this->assertElementDoesNotExist(self::TOKEN, $plainId);

        // a file which has more than its content is not deleted: it is only removed from the folder, if it stays reachable
        $taggedId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'tagged.tmp', 'newer');
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $taggedId), self::TOKEN, ['description' => 'keep me'])->getStatusCode());
        $source = $this->webDavPath($folderId, 'tagged.tmp');
        $destination = $this->webDavPath($folderId, 'invoice.pdf');
        $this->assertIsProblemResponse($this->move($source, $destination), 409);
        $this->assertFileContent(self::TOKEN, $dataId, 'new');
        $otherId = $this->createFolder();
        $this->relate('OWNS', $otherId, $taggedId);
        $this->assertSame(204, $this->move($source, $destination)->getStatusCode());
        $this->assertFileContent(self::TOKEN, $dataId, 'newer');
        $this->assertSame([$taggedId], $this->getChildIds(self::TOKEN, $otherId));
        $this->assertSame([$dataId], $this->getChildIds(self::TOKEN, $folderId));

        // implicit files can't replace anything
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'other.txt', 'other');
        $this->assertIsProblemResponse($this->move($this->webDavPath($folderId, 'invoice.pdf'), $this->webDavPath($folderId, 'other.txt')), 409);
    }

    public function testDeletingTheSourceRequiresDeleteAccessToIt(): void
    {
        $folderId = $this->createFolder();
        $dataId = $this->createChildWithFile(self::TOKEN, $folderId, 'Data', 'invoice.pdf', 'old');
        $plainId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'plain.tmp', 'new');
        foreach (['READ', 'CREATE', 'UPDATE'] as $access) {
            $this->relate(sprintf('HAS_%s_ACCESS', $access), $this->getReaderId(), $folderId);
        }
        // allows to delete the `OWNS` relations of the folder, but not the files in it
        $this->relate('HAS_DELETE_ACCESS', $this->getReaderId(), $folderId, ['onLabel' => 'Folder']);

        $response = $this->move($this->webDavPath($folderId, 'plain.tmp'), $this->webDavPath($folderId, 'invoice.pdf'), token: self::READER_TOKEN);

        $this->assertIsProblemResponse($response, 403);
        $this->assertFileContent(self::TOKEN, $plainId, 'new');
        $this->assertFileContent(self::TOKEN, $dataId, 'old');
    }

    public function testReplacingAFileCanNotCreateACycle(): void
    {
        $folderId = $this->createFolder();
        $sourceId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'source.txt', 'new');
        $replacedId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'target.txt', 'old');
        // an owner of the replaced file which is below the source: the source would end up below itself
        $belowId = $this->createChild(self::TOKEN, $sourceId, 'Data', 'below');
        $this->relate('OWNS', $belowId, $replacedId);

        $response = $this->move($this->webDavPath($folderId, 'source.txt'), $this->webDavPath($folderId, 'target.txt'));

        $this->assertIsProblemResponse($response, 409);
        $this->assertFileContent(self::TOKEN, $replacedId, 'old');
    }

    public function testReplacingAFileTakesOverItsStateOnlyIfItHasNone(): void
    {
        $folderId = $this->createFolder();
        $stateId = $this->createChild(self::TOKEN, self::ROOT, 'State', 'state-'.bin2hex(random_bytes(4)));
        $ownStateId = $this->createChild(self::TOKEN, self::ROOT, 'State', 'state-'.bin2hex(random_bytes(4)));
        $oldId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'old');
        $this->relate('HAS_STATE', $oldId, $stateId);
        $newId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.tmp', 'new');

        $this->assertSame(204, $this->move($this->webDavPath($folderId, 'a.tmp'), $this->webDavPath($folderId, 'a.txt'))->getStatusCode());
        $this->findRelation($newId, 'HAS_STATE', $newId, $stateId);

        $otherId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'b.tmp', 'newer');
        $this->relate('HAS_STATE', $otherId, $ownStateId);
        $this->assertSame(204, $this->move($this->webDavPath($folderId, 'b.tmp'), $this->webDavPath($folderId, 'a.txt'))->getStatusCode());
        $states = array_values(array_filter($this->getRelations($otherId), static fn (array $relation): bool => 'HAS_STATE' === $relation['type']));
        $this->assertSame([$ownStateId], array_column($states, 'end'));
    }

    public function testLocks(): void
    {
        $sourceId = $this->createFolder();
        $targetId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $sourceId, 'File', 'a.txt', 'content');
        $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $lock = function (string $uri) use ($body): string {
            $response = $this->runUploadRequest('LOCK', $uri, $body, self::TOKEN, ['Content-Type' => 'application/xml; charset=utf-8']);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

            return $response->getHeaderLine('Lock-Token');
        };
        $fileToken = $lock($this->webDavPath($sourceId, 'a.txt'));
        $folderToken = $lock($this->webDavPath($targetId).'');
        $source = $this->webDavPath($sourceId, 'a.txt');
        $destination = $this->webDavPath($targetId, 'a.txt');

        $this->assertIsProblemResponse($this->move($source, $destination), 423);
        $this->assertIsProblemResponse($this->move($source, $destination, ['If' => sprintf('(%s)', $fileToken)]), 423);
        $tokens = implode(' ', array_map(static fn (int $i): string => sprintf('(<opaquelocktoken:unknown%08d>)', $i), range(1, 9)));
        $this->assertIsProblemResponse($this->move($source, $destination, ['If' => sprintf('%s (%s) (%s)', $tokens, $fileToken, $folderToken)]), 400);

        $response = $this->move($source, $destination, ['If' => sprintf('(%s) (%s) (<opaquelocktoken:unrelated0000>)', $fileToken, $folderToken)]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        // the lock belongs to the element, which still exists
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/%s', $fileId), self::TOKEN, ['note' => 'x']), 423);
    }

    public function testMoveStopsUnfinishedUploads(): void
    {
        $folderId = $this->createFolder();
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'a.txt', 'content');
        $chunk = str_repeat('a', 5 * 1024 * 1024);
        $response = $this->sendFile(self::TOKEN, 'PUT', $fileId, $chunk, ['Upload-Complete' => '?0']);
        $this->assertSame(204, $response->getStatusCode());
        $uploadId = $this->getUuidFromLocation($response);

        $this->assertSame(201, $this->move($this->webDavPath($folderId, 'a.txt'), $this->webDavPath($folderId, 'b.md'))->getStatusCode());

        $response = $this->runUploadRequest('PATCH', sprintf('/upload/%s', $uploadId), 'end', self::TOKEN, [
            'Content-Type' => 'application/partial-upload',
            'Upload-Offset' => (string) strlen($chunk),
            'Upload-Complete' => '?1',
        ]);
        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame('failed', $this->runHeadRequest(sprintf('/upload/%s', $uploadId), self::TOKEN)->getHeaderLine('Upload-Finalization-State'));
        $this->assertFileContent(self::TOKEN, $fileId, 'content');
    }

    public function testInvalidRequests(): void
    {
        $folderId = $this->createFolder();
        $subId = $this->createChild(self::TOKEN, $folderId, 'Folder', 'sub');
        $source = $this->webDavPath($folderId, 'sub');
        $destination = $this->webDavPath($folderId, 'moved');

        $this->assertIsProblemResponse($this->move($source, null), 400);
        $this->assertIsProblemResponse($this->move($source, $destination.'?a=b'), 400);
        $this->assertIsProblemResponse($this->move($source, '/somewhere/else'), 400);
        $this->assertIsProblemResponse($this->move($source, $destination, ['Overwrite' => 'maybe']), 400);
        $this->assertIsProblemResponse($this->move($source, $destination, ['Depth' => '0']), 400);
        $this->assertIsProblemResponse($this->move($source, 'http://elsewhere.example'.$destination), 502);
        $this->assertIsProblemResponse($this->move($source, 'http://host:99999999'.$destination), 400);
        $this->assertIsProblemResponse($this->move($this->webDavPath($folderId), $destination), 403);
        $this->assertIsProblemResponse($this->move($source, $this->webDavPath($folderId)), 403);
        $this->assertIsProblemResponse($this->move($source, $this->webDavPath($folderId, 'missing', 'moved')), 409);
        $this->assertIsProblemResponse($this->move($this->webDavPath($folderId, 'missing'), $destination), 404);
        $this->assertSame([$subId], $this->getChildIds(self::TOKEN, $folderId));
    }

    public function testReaderCanNotMove(): void
    {
        $name = 'readonly-'.bin2hex(random_bytes(6));
        $this->createChild(self::TOKEN, self::ROOT, 'Folder', $name);

        $response = $this->move($this->webDavPath(self::ROOT, $name), $this->webDavPath(self::ROOT, $name.'-renamed'), token: self::READER_TOKEN);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testOptionsAnnouncesMove(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT, 'anything'), self::TOKEN);

        $this->assertStringContainsString('MOVE', $response->getHeaderLine('Allow'));
    }
}
