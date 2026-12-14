<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\Group;

#[Group('test')]
class DeleteWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavDeleteScenarioAa';
    private const string ROOT = '02IiNr0FNRCkxvIMwZHCmqF9S5MeOQPQYVTdT';
    private const string FILE = '02IiNr0FNRCkxwJbeBEJn5PStflMkCruBWuNf';
    private const string IMPLICIT_FILE = '02IiNr0FNRCkxxM6XVuxKVNjLvCi67SzW5oiq';

    public function testDeleteExplicitFile(): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'file.txt'), self::TOKEN));

        $this->assertElementDoesNotExist(self::TOKEN, self::FILE);
        $this->assertFileDoesNotExistInStorage(self::FILE);
    }

    public function testDeleteImplicitFileOnlyRemovesTheBinary(): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'implicit.txt'), self::TOKEN));

        $this->assertElementHasNoFile(self::TOKEN, self::IMPLICIT_FILE);
        $this->assertFileDoesNotExistInStorage(self::IMPLICIT_FILE);
    }

    public function testDeleteEmptyFolder(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'empty-folder');

        $this->assertIsDeletedResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'empty-folder', ''), self::TOKEN));

        $this->assertElementDoesNotExist(self::TOKEN, $folderId);
    }

    public function testImplicitFolderDisappearsWithItsLastFile(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Data', 'vanishing-folder');
        $fileId = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'last.txt', 'last');
        $folder = $this->webDavPath(self::ROOT, 'vanishing-folder');
        $this->assertSame(405, $this->runRequest('GET', $folder, self::TOKEN)->getStatusCode());

        $this->assertIsDeletedResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'vanishing-folder', 'last.txt'), self::TOKEN));

        $this->assertElementDoesNotExist(self::TOKEN, $fileId);
        $this->assertElementExists(self::TOKEN, $folderId);
        $this->assertIsProblemResponse($this->runRequest('GET', $folder, self::TOKEN), 404);
    }

    public function testDeleteRoot(): void
    {
        $this->assertIsProblemResponse($this->runDeleteRequest($this->webDavPath(self::ROOT), self::TOKEN), 403);
        $this->assertElementExists(self::TOKEN, self::ROOT);
    }

    public function testDeleteMissingFile(): void
    {
        $this->assertIsProblemResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'unknown.txt'), self::TOKEN), 404);
    }

    public function testConditionalDelete(): void
    {
        $fileId = $this->createChildWithFile(self::TOKEN, self::ROOT, 'File', 'conditional-delete.txt', 'x');
        $uri = $this->webDavPath(self::ROOT, 'conditional-delete.txt');

        $this->assertIsProblemResponse($this->runDeleteRequest($uri, self::TOKEN, ['If-Match' => '"wrong"']), 412);
        $etag = $this->runRequest('GET', $uri, self::TOKEN)->getHeaderLine('ETag');
        $this->assertIsDeletedResponse($this->runDeleteRequest($uri, self::TOKEN, ['If-Match' => $etag]));

        $this->assertElementDoesNotExist(self::TOKEN, $fileId);
    }

    public function testDeleteWithoutDeleteAccess(): void
    {
        $uri = $this->webDavPath('02IiNr0FNRCkxkNSYxzMW7zlnMdXPPu9dKT6g', 'folder');

        $this->assertIsProblemResponse($this->runDeleteRequest($uri, 'secret-token:WebDavPutReaderAaaaaaa'), 403);
    }
}
