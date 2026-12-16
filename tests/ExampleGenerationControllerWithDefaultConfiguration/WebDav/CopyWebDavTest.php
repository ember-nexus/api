<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The created folders are deleted again, the scenario `endpoint.webdav.copy` stays as it is.
 */
class CopyWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/copy-webdav/';
    private const string TOKEN = 'secret-token:WebDavCopyScenarioAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavCopyReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ2srVZxUTPOqHmc96X8qr76N4NnYN';

    private function copy(string $name, ?string $destination, string $token = self::TOKEN, array $headers = []): ResponseInterface
    {
        if (null !== $destination) {
            $headers['Destination'] = sprintf('/webdav/%s/%s', self::ROOT, $destination);
        }

        return $this->runRequest('COPY', sprintf('/webdav/%s/%s', self::ROOT, $name), $token, headers: $headers);
    }

    private function createFolder(string $name): void
    {
        $this->assertSame(201, $this->runRequest('MKCOL', sprintf('/webdav/%s/%s', self::ROOT, $name), self::TOKEN)->getStatusCode());
    }

    private function deleteFolder(string $name): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/%s', self::ROOT, $name), self::TOKEN));
    }

    public function testCopyWebDavSuccess201And204(): void
    {
        $this->createFolder('example-copy-source');

        $response = $this->copy('example-copy-source', 'example-copy');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'201-response-header.txt',
            $response
        );

        // the content of the file at the destination is replaced
        $this->putFile('example-a.txt', 'a');
        $this->putFile('example-b.txt', 'b');
        $response = $this->copy('example-a.txt', 'example-b.txt');
        $this->assertSame(204, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'204-response-header.txt',
            $response
        );

        // more than `webdav.copy.maxSynchronousElements`
        for ($i = 0; $i < 25; ++$i) {
            $this->createFolder(sprintf('example-copy-source/%d', $i));
        }
        $response = $this->copy('example-copy-source', 'example-large-copy');
        $this->assertSame(202, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'202-response-header.txt',
            $response
        );
        \Safe\exec('DISABLE_CRON=0 php bin/console cron:copy-descendants --drain 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode);

        foreach (['example-copy-source', 'example-copy', 'example-large-copy', 'example-a.txt', 'example-b.txt'] as $name) {
            $this->deleteFolder($name);
        }
    }

    private function putFile(string $name, string $content): void
    {
        $response = $this->runUploadRequest('PUT', sprintf('/webdav/%s/%s', self::ROOT, $name), $content, self::TOKEN, ['Content-Type' => 'application/octet-stream']);
        $this->assertSame(201, $response->getStatusCode());
    }

    public function testCopyWebDavFailures(): void
    {
        $this->createFolder('example-source');

        $response = $this->copy('example-source', null);
        $this->assertIsProblemResponse($response, 400);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'400-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'400-response-body.json',
            $response
        );

        $response = $this->copy('example-source', 'example-copied', self::READER_TOKEN);
        $this->assertIsProblemResponse($response, 403);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'403-response-body.json',
            $response
        );

        $response = $this->copy('example-source', 'missing/example-copied');
        $this->assertIsProblemResponse($response, 409);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'409-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'409-response-body.json',
            $response
        );

        $this->createFolder('example-existing');
        $response = $this->copy('example-source', 'example-existing', headers: ['Overwrite' => 'F']);
        $this->assertIsProblemResponse($response, 412);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'412-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'412-response-body.json',
            $response
        );

        $response = $this->runRequest('COPY', sprintf('/webdav/%s/example-source', self::ROOT), self::TOKEN, headers: ['Destination' => 'https://other.example.com/webdav/example']);
        $this->assertIsProblemResponse($response, 502);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'502-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'502-response-body.json',
            $response
        );

        // the root of the path has a fixed id, so the message of the recording does not change between runs
        $lock = $this->runUploadRequest(
            'LOCK',
            sprintf('/webdav/%s/', self::ROOT),
            '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>',
            self::TOKEN,
            ['Content-Type' => 'application/xml', 'Depth' => '0']
        );
        $this->assertSame(200, $lock->getStatusCode());
        $response = $this->copy('example-source', 'example-copied');
        $this->assertIsProblemResponse($response, 423);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'423-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'423-response-body.json',
            $response
        );

        $this->assertSame(204, $this->runRequest('UNLOCK', sprintf('/webdav/%s/', self::ROOT), self::TOKEN, headers: ['Lock-Token' => $lock->getHeaderLine('Lock-Token')])->getStatusCode());
        $this->deleteFolder('example-source');
        $this->deleteFolder('example-existing');
    }

    public function testCopyWebDavFailure401(): void
    {
        $response = $this->copy('example-source', 'example-copied', 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'401-response-body.json',
            $response
        );
    }

    public function testCopyWebDavFailure404(): void
    {
        $response = $this->copy('missing', 'example-copied');
        $this->assertIsProblemResponse($response, 404);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'404-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'404-response-body.json',
            $response
        );
    }
}
