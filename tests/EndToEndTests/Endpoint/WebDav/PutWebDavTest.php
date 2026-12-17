<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use PHPUnit\Framework\Attributes\Group;

#[Group('test')]
class PutWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavPutScenarioAaaaa';
    private const string READER_TOKEN = 'secret-token:WebDavPutReaderAaaaaaa';
    private const string ROOT = '02IiNr0FNRCkxkNSYxzMW7zlnMdXPPu9dKT6g';
    private const string FILE = '02IiNr0FNRCkxlRP9Bn0YwsJXYzaOYQ7orZ3J';
    private const string FILE_WITHOUT_BINARY = '02IiNr0FNRCkxmSocnP7TD8RUm4IFZEsLhalL';
    private const string IMPLICIT_FILE = '02IiNr0FNRCkxnV1V2B2kosjcSxE73gXiwfOZ';
    private const string IMPLICIT_FOLDER = '02IiNr0FNRCkxoYCy6ZjyGCbsbMIYjImIUEwZ';

    public function testReplaceExplicitFile(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'existing.txt');

        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $uri, 'Content after PUT.'));

        $this->assertFileContent(self::TOKEN, self::FILE, 'Content after PUT.');
    }

    public function testReplaceImplicitFile(): void
    {
        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'implicit.txt'), 'New implicit content.'));

        $this->assertFileContent(self::TOKEN, self::IMPLICIT_FILE, 'New implicit content.');
    }

    public function testAddBinaryToFileWithoutOne(): void
    {
        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'without-binary.txt'), 'First content.'));

        $this->assertFileContent(self::TOKEN, self::FILE_WITHOUT_BINARY, 'First content.');
    }

    public function testCreateFile(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'put-create');
        // decomposed characters are stored composed
        $uri = $this->webDavPath(self::ROOT, 'put-create', "U\u{308}bersicht 100% #1.tar.gz");

        $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $uri, 'Created by PUT.'), false);

        $childIds = $this->getChildIds(self::TOKEN, $folderId);
        $this->assertCount(1, $childIds);
        $element = $this->getBody($this->runRequest('GET', sprintf('/%s', $childIds[0]), self::TOKEN));
        $this->assertSame('File', $element['type']);
        $this->assertSame('Übersicht 100% #1.tar.gz', $element['data']['name']);
        $this->assertFileContent(self::TOKEN, $childIds[0], 'Created by PUT.');
        $this->assertSame('gz', $element['file']['extension']);
        // the name contains the extension already, it is not appended a second time
        $this->assertStringContainsString(
            "filename*=utf-8''%C3%9Cbersicht%20100%25%20%231.tar.gz",
            $this->runRequest('GET', sprintf('/%s/file', $childIds[0]), self::TOKEN)->getHeaderLine('Content-Disposition')
        );

        // the second PUT replaces the file
        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $uri, 'Replaced by PUT.'));
        $this->assertSame($childIds, $this->getChildIds(self::TOKEN, $folderId));
        $this->assertFileContent(self::TOKEN, $childIds[0], 'Replaced by PUT.');
    }

    public function testExtensionFollowsTheFileName(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'put-extension');
        $withExtension = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'notes.md', 'a');
        $withoutExtension = $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'report', 'a');

        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $this->webDavPath($folderId, 'notes.md'), 'b'));
        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $this->webDavPath($folderId, 'report'), 'b'));

        // uploads without file name got the extension `bin`; a name without extension keeps it
        foreach ([[$withExtension, 'md', 'notes.md'], [$withoutExtension, 'bin', 'report.bin']] as [$id, $extension, $downloadName]) {
            $element = $this->getBody($this->runRequest('GET', sprintf('/%s', $id), self::TOKEN));
            $this->assertSame($extension, $element['file']['extension']);
            $this->assertFileContent(self::TOKEN, $id, 'b');
            $this->assertSame(
                sprintf('inline; filename=%s', $downloadName),
                $this->runRequest('GET', sprintf('/%s/file', $id), self::TOKEN)->getHeaderLine('Content-Disposition')
            );
        }
    }

    public function testCreateEmptyFileAndFileWithPhpExtension(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'put-special');
        foreach (['empty.txt' => '', 'index.php' => '<?php echo 1;'] as $name => $content) {
            $uri = $this->webDavPath($folderId, $name);
            $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $uri, $content), false);
            $response = $this->runRequest('GET', $uri, self::TOKEN);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($content, (string) $response->getBody());
        }
        $this->assertCount(2, $this->getChildIds(self::TOKEN, $folderId));
    }

    public function testCreateFileInImplicitFolder(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'implicit-folder', 'added.txt');

        $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $uri, 'Added.'), false);

        $this->assertCount(2, $this->getChildIds(self::TOKEN, self::IMPLICIT_FOLDER));
    }

    public function testPutWithoutParent(): void
    {
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'unknown', 'file.txt'), 'x'), 409);
        // a file can't be a parent
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'existing.txt', 'file.txt'), 'x'), 409);
        // an unknown root
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $this->webDavPath('02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh', 'file.txt'), 'x'), 409);
    }

    public function testPutToCollection(): void
    {
        $response = $this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'folder'), 'x');

        $this->assertIsProblemResponse($response, 405);
        $this->assertSame('DELETE, OPTIONS', $response->getHeaderLine('Allow'));
    }

    public function testPutWithContentRange(): void
    {
        $response = $this->putWebDav(self::TOKEN, $this->webDavPath(self::ROOT, 'existing.txt'), 'x', ['Content-Range' => 'bytes 0-0/10']);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testConditionalPut(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'put-conditional');
        $uri = $this->webDavPath($folderId, 'conditional.txt');

        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $uri, 'x', ['If-Match' => '*']), 412);
        $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $uri, 'first', ['If-None-Match' => '*']), false);
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $uri, 'second', ['If-None-Match' => '*']), 412);
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $uri, 'second', ['If-Match' => '"wrong"']), 412);
        $etag = $this->runRequest('GET', $uri, self::TOKEN)->getHeaderLine('ETag');
        $this->assertNoContentResponse($this->putWebDav(self::TOKEN, $uri, 'second', ['If-Match' => $etag]));
        $this->assertSame('second', (string) $this->runRequest('GET', $uri, self::TOKEN)->getBody());
    }

    public function testPutWithReadAccessOnly(): void
    {
        $this->assertIsProblemResponse($this->putWebDav(self::READER_TOKEN, $this->webDavPath(self::ROOT, 'existing.txt'), 'x'), 403);
        $this->assertIsProblemResponse($this->putWebDav(self::READER_TOKEN, $this->webDavPath(self::ROOT, 'new-by-reader.txt'), 'x'), 403);
    }

    public function testPutByAnonymousUser(): void
    {
        $response = $this->runUploadRequest('PUT', $this->webDavPath(self::ROOT, 'existing.txt'), 'x');

        // denied anonymous users are challenged, so that WebDAV clients ask for credentials
        $this->assertIsProblemResponse($response, 401);
    }
}
