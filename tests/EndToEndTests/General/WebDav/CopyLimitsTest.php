<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General\WebDav;

use App\Tests\EndToEndTests\Command\BaseCronTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * `COPY` against the instance `api-anonymous-readonly-true`, whose limits of `webdav.copy` are low: 5 elements at all,
 * 2 elements and 32 bytes within a request. The worker is run by the test itself.
 */
#[Group('anonymous-readonly-true')]
class CopyLimitsTest extends BaseCronTestCase
{
    private const string COPY_TOKEN = 'secret-token:WebDavCopyScenarioAaaa';
    private const string ROOT = '02IiNr0GQ2srVZxUTPOqHmc96X8qr76N4NnYN';
    private const string LARGE = 'This content is larger than the limit of a synchronous copy.';

    public function testTooManyElementsAreRefused(): void
    {
        $folderId = $this->createFolder();
        $sourceId = $this->createChild($folderId, 'Folder', 'source');
        for ($i = 0; $i < 4; ++$i) {
            $this->createChild($sourceId, 'Folder', (string) $i);
        }
        $source = $this->path($folderId, 'source');

        // the folder and its four children are exactly the limit
        $this->assertSame(202, $this->copy($source, $this->path($folderId, 'copy'))->getStatusCode());
        $this->runCopy();

        $this->createChild($sourceId, 'Folder', '4');
        $this->assertIsProblemResponse($this->copy($source, $this->path($folderId, 'too-large')), 409);
        $this->assertCount(2, $this->getChildIds($folderId));
    }

    public function testLargeFileIsReservedAndFilledByTheWorker(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'large.txt', self::LARGE);
        $source = $this->path($folderId, 'large.txt');
        $destination = $this->path($folderId, 'copy.txt');

        $this->assertSame(202, $this->copy($source, $destination)->getStatusCode());

        $this->assertCount(2, $this->getChildIds($folderId));
        $this->assertSame(404, $this->runRequest('GET', $destination, self::COPY_TOKEN)->getStatusCode());
        // the name is taken already
        $this->assertIsProblemResponse($this->copy($source, $destination, ['Overwrite' => 'F']), 412);
        $this->runCopy();
        $this->assertContent(self::LARGE, $destination);
    }

    public function testContentWrittenToAPendingFileStays(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'large.txt', self::LARGE);
        $destination = $this->path($folderId, 'copy.txt');
        $this->assertSame(202, $this->copy($this->path($folderId, 'large.txt'), $destination)->getStatusCode());
        $this->assertSame(204, $this->put($destination, 'mine')->getStatusCode());

        $this->runCopy();

        $this->assertContent('mine', $destination);
    }

    public function testLargeReplacementIsDoneByTheWorker(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'large.txt', self::LARGE);
        $this->createFile($folderId, 'old.txt', 'old');
        $destination = $this->path($folderId, 'old.txt');

        $this->assertSame(202, $this->copy($this->path($folderId, 'large.txt'), $destination)->getStatusCode());

        $this->assertContent('old', $destination);
        $this->runCopy();
        $this->assertContent(self::LARGE, $destination);
        $this->assertCount(2, $this->getChildIds($folderId));
    }

    public function testReplacementRespectsLocksTakenLater(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'large.txt', self::LARGE);
        $this->createFile($folderId, 'old.txt', 'old');
        $destination = $this->path($folderId, 'old.txt');
        $this->assertSame(202, $this->copy($this->path($folderId, 'large.txt'), $destination)->getStatusCode());
        $this->lock($destination);

        $this->runCopy();

        $this->assertContent('old', $destination);
    }

    public function testReplacementUsesTheLockOfItsRequest(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'large.txt', self::LARGE);
        $this->createFile($folderId, 'old.txt', 'old');
        $destination = $this->path($folderId, 'old.txt');
        $token = $this->lock($destination);
        $this->assertSame(202, $this->copy($this->path($folderId, 'large.txt'), $destination, ['If' => sprintf('(%s)', $token)])->getStatusCode());

        $this->runCopy();

        $this->assertContent(self::LARGE, $destination);
    }

    public function testImplicitDestinationIsReadOnly(): void
    {
        $folderId = $this->createFolder();
        $this->createFile($folderId, 'new.txt', 'new');
        $dataId = $this->createChild($folderId, 'Data', 'implicit.txt');
        $this->assertIsCreatedResponse($this->sendFile(self::COPY_TOKEN, 'POST', $dataId, 'old'), false);

        $response = $this->copy($this->path($folderId, 'new.txt'), $this->path($folderId, 'implicit.txt'));

        $this->assertIsProblemResponse($response, 403);
        $this->assertContent('old', $this->path($folderId, 'implicit.txt'));
    }

    private function createFolder(): string
    {
        return $this->createChild(self::ROOT, 'Folder', 'limits-'.bin2hex(random_bytes(6)));
    }

    private function createChild(string $parentId, string $type, string $name): string
    {
        $response = $this->runPostRequest(sprintf('/%s', $parentId), self::COPY_TOKEN, ['type' => $type, 'data' => ['name' => $name]]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function createFile(string $folderId, string $name, string $content): void
    {
        $this->assertSame(201, $this->put($this->path($folderId, $name), $content)->getStatusCode());
    }

    private function put(string $uri, string $content): ResponseInterface
    {
        return $this->runUploadRequest('PUT', $uri, $content, self::COPY_TOKEN, ['Content-Type' => 'application/octet-stream']);
    }

    private function path(string $folderId, string $name): string
    {
        return sprintf('/webdav/%s/%s', $folderId, $name);
    }

    private function lock(string $uri): string
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $response = $this->runUploadRequest('LOCK', $uri, $body, self::COPY_TOKEN, ['Content-Type' => 'application/xml; charset=utf-8']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $response->getHeaderLine('Lock-Token');
    }

    /**
     * @param array<string, string> $headers
     */
    private function copy(string $uri, string $destination, array $headers = []): ResponseInterface
    {
        return $this->runRequest('COPY', $uri, self::COPY_TOKEN, headers: ['Destination' => $destination] + $headers);
    }

    private function assertContent(string $content, string $uri): void
    {
        $response = $this->runRequest('GET', $uri, self::COPY_TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($content, (string) $response->getBody());
    }

    /**
     * @return array<string>
     */
    private function getChildIds(string $parentId): array
    {
        $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $parentId), self::COPY_TOKEN));

        return array_column($body['nodes'], 'id');
    }

    private function runCopy(): void
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:copy-descendants --drain');
        $this->assertSame(0, $exitCode, $output);
    }
}
