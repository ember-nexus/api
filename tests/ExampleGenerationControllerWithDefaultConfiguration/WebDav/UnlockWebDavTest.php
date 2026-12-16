<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\WebDav;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The file which the examples lock is deleted again, the scenario `endpoint.webdav.lock` stays as it is.
 */
class UnlockWebDavTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/api-endpoints/webdav/unlock-webdav/';
    private const string OWNER = 'secret-token:WebDavLockOwnerAaaaaaa';
    private const string OTHER = 'secret-token:WebDavLockOtherAaaaaaa';
    private const string ROOT = '02IiNr0GQ0YXwRhzkqqZ1fADcu61xsjK8F9KK';

    private function uri(string $name = 'example-unlock.txt'): string
    {
        return sprintf('/webdav/%s/%s', self::ROOT, $name);
    }

    private function lockFile(): string
    {
        $lockInfo = (string) file_get_contents(self::PATH_TO_ROOT.'tests/Recordings/api-endpoints/webdav/lock-webdav/200-request-body.xml');
        $response = $this->runUploadRequest('LOCK', $this->uri(), $lockInfo, self::OWNER, ['Content-Type' => 'application/xml']);
        $this->assertSame(201, $response->getStatusCode());

        return $response->getHeaderLine('Lock-Token');
    }

    private function unlock(string $lockToken, string $token = self::OWNER, string $name = 'example-unlock.txt'): ResponseInterface
    {
        return $this->runRequest('UNLOCK', $this->uri($name), $token, headers: '' === $lockToken ? [] : ['Lock-Token' => $lockToken]);
    }

    private function assertRecordedHeaders(string $file, ResponseInterface $response): void
    {
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.$file, $response);
    }

    private function assertRecordedProblem(int $status, ResponseInterface $response): void
    {
        $this->assertIsProblemResponse($response, $status);
        $this->assertRecordedHeaders($status.'-response-header.txt', $response);
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, self::RECORDINGS.$status.'-response-body.json', $response);
    }

    public function testUnlockWebDavSuccess204(): void
    {
        $lockToken = $this->lockFile();

        $response = $this->unlock($lockToken);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertRecordedHeaders('204-response-header.txt', $response);
        $this->assertSame(204, $this->runDeleteRequest($this->uri(), self::OWNER)->getStatusCode());
    }

    public function testUnlockWebDavFailures(): void
    {
        $lockToken = $this->lockFile();

        $this->assertRecordedProblem(400, $this->unlock(''));
        $this->assertRecordedProblem(401, $this->unlock($lockToken, 'thisTokenDoesNotExist'));
        $this->assertRecordedProblem(403, $this->unlock($lockToken, self::OTHER));
        $this->assertRecordedProblem(404, $this->unlock($lockToken, name: 'missing.txt'));
        $this->assertRecordedProblem(409, $this->unlock('<opaquelocktoken:00000000-0000-4000-8000-000000000000>'));

        $this->assertSame(204, $this->unlock($lockToken)->getStatusCode());
        $this->assertSame(204, $this->runDeleteRequest($this->uri(), self::OWNER)->getStatusCode());
    }
}
