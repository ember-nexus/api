<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The files which the examples lock are deleted again, the scenario `endpoint.webdav.lock` stays as it is.
 */
class LockWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/lock-webdav/';
    private const string OWNER = 'secret-token:WebDavLockOwnerAaaaaaa';
    private const string OTHER = 'secret-token:WebDavLockOtherAaaaaaa';
    private const string READER = 'secret-token:WebDavLockReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ0YXwRhzkqqZ1fADcu61xsjK8F9KK';
    private const array HEADERS = ['Content-Type' => 'application/xml'];
    // the token and the remaining time differ with every request, and with the token the length of the answer
    private const array VOLATILE_HEADERS = ['Lock-Token:', 'Content-Length:'];
    private const array VOLATILE_LINES = ['<D:href>opaquelocktoken:', '<D:timeout>'];

    private function lock(string $name, string $token = self::OWNER, ?string $body = null): ResponseInterface
    {
        $body ??= (string) file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'200-request-body.xml');

        return $this->runUploadRequest('LOCK', sprintf('/webdav/%s/%s', self::ROOT, $name), $body, $token, self::HEADERS);
    }

    private function unlock(string $name, ResponseInterface $lockResponse): void
    {
        $response = $this->runRequest('UNLOCK', sprintf('/webdav/%s/%s', self::ROOT, $name), self::OWNER, headers: ['Lock-Token' => $lockResponse->getHeaderLine('Lock-Token')]);
        $this->assertSame(204, $response->getStatusCode());
    }

    /**
     * @param list<string> $ignoredHeaders
     */
    private function assertRecordedHeaders(string $file, ResponseInterface $response, array $ignoredHeaders = []): void
    {
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.$file, $response, $ignoredHeaders);
    }

    public function testLockWebDavSuccess200(): void
    {
        $this->assertSame(201, $this->runUploadRequest('PUT', sprintf('/webdav/%s/example-lock.txt', self::ROOT), 'content', self::OWNER, ['Content-Type' => 'text/plain'])->getStatusCode());

        $response = $this->lock('example-lock.txt');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertRecordedHeaders('200-response-header.txt', $response, self::VOLATILE_HEADERS);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'200-response-body.xml', $response, false, self::VOLATILE_LINES);

        // a second, shared lock is not possible: the file has an exclusive lock
        $conflict = $this->lock('example-lock.txt', self::OTHER);
        $this->assertIsProblemResponse($conflict, 423);
        $this->assertRecordedHeaders('423-response-header.txt', $conflict);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'423-response-body.json', $conflict);

        $this->unlock('example-lock.txt', $response);
        $this->assertSame(204, $this->runDeleteRequest(sprintf('/webdav/%s/example-lock.txt', self::ROOT), self::OWNER)->getStatusCode());
    }

    public function testLockWebDavSuccess201(): void
    {
        $response = $this->lock('example-lock-new.txt');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertRecordedHeaders('201-response-header.txt', $response, self::VOLATILE_HEADERS);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'201-response-body.xml', $response, false, self::VOLATILE_LINES);

        $this->unlock('example-lock-new.txt', $response);
        $this->assertSame(204, $this->runDeleteRequest(sprintf('/webdav/%s/example-lock-new.txt', self::ROOT), self::OWNER)->getStatusCode());
    }

    public function testLockWebDavFailure400(): void
    {
        $response = $this->lock('example-lock-new.txt', self::OWNER, 'this is not xml');

        $this->assertIsProblemResponse($response, 400);
        $this->assertRecordedHeaders('400-response-header.txt', $response);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'400-response-body.json', $response);
    }

    public function testLockWebDavFailure401(): void
    {
        $response = $this->lock('example-lock-new.txt', 'thisTokenDoesNotExist');

        $this->assertIsProblemResponse($response, 401);
        $this->assertRecordedHeaders('401-response-header.txt', $response);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'401-response-body.json', $response);
    }

    public function testLockWebDavFailure403(): void
    {
        $response = $this->lock('example-lock-new.txt', self::READER);

        $this->assertIsProblemResponse($response, 403);
        $this->assertRecordedHeaders('403-response-header.txt', $response);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'403-response-body.json', $response);
    }

    public function testLockWebDavFailure409(): void
    {
        $response = $this->runUploadRequest('LOCK', sprintf('/webdav/%s/missing/example-lock-new.txt', self::ROOT), (string) file_get_contents(self::PATH_TO_ROOT.self::RECORDINGS.'200-request-body.xml'), self::OWNER, self::HEADERS);

        $this->assertIsProblemResponse($response, 409);
        $this->assertRecordedHeaders('409-response-header.txt', $response);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.'409-response-body.json', $response);
    }
}
