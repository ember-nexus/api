<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Rendition;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The tokens are the ones of the reference dataset scenarios `endpoint.rendition` and `endpoint.worker`.
 */
class RenditionExampleTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** carries the capability rendition.write */
    private const string WRITE_TOKEN = 'secret-token:e05bda7406cdd359793c69';
    private const string NO_CAPABILITY_TOKEN = 'secret-token:76afd0a673f0efedfb6ec7';
    /** carries the capability worker.define */
    private const string WORKER_ADMIN_TOKEN = 'secret-token:iHXMA3AqhiAWud9pw38hQv';
    private const string RUNNER_ID = '02IiNr0GQHMsdj5QkGaqAqfO8Nh08VPWUjnjS';
    private const string RUNNER_TOKEN = 'secret-token:guUs3KFuJKXv9YMVqQ0XQu';
    private const string CONTENT = 'RIFF....WEBPVP8 example';

    private const array VOLATILE = ['At"', 'By"', '"instance"', '"id"', '"first"', '"last"'];

    private function assertRecorded(ResponseInterface $response, string $endpoint, int $statusCode, bool $hasBody = false): void
    {
        $this->assertSame($statusCode, $response->getStatusCode(), (string) $response->getBody());
        $base = sprintf('tests/Recordings/api-endpoints/rendition/%s/%d-response-', $endpoint, $statusCode);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, $base.'header.txt', $response, ['ETag', 'Location', 'Content-Length', 'Content-Disposition', 'Repr-Digest']);
        if ($hasBody) {
            $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, $base.'body.json', $response, true, self::VOLATILE);
        }
    }

    private function createDocument(string $type = 'Data'): string
    {
        $response = $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => $type, 'data' => ['name' => 'Quarterly report']]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return basename($response->getHeader('Location')[0]);
    }

    private function createElementWithFile(string $type = 'Data'): string
    {
        $id = $this->createDocument($type);
        $response = $this->runUploadRequest('PUT', '/'.$id.'/file', 'source file', self::WRITE_TOKEN, ['Content-Type' => 'text/plain']);
        $this->assertContains($response->getStatusCode(), [201, 204], (string) $response->getBody());

        return $id;
    }

    private function put(string $id, string $token = self::WRITE_TOKEN, string $name = 'thumbnail', string $content = self::CONTENT): ResponseInterface
    {
        return $this->runUploadRequest('PUT', sprintf('/%s/rendition/%s', $id, $name), $content, $token, ['Content-Type' => 'image/webp', 'Content-Disposition' => 'attachment; filename="thumbnail.webp"']);
    }

    public function testDefinitions(): void
    {
        $this->assertRecorded($this->runGetRequest('/rendition', self::WRITE_TOKEN), 'get-rendition-definition-collection', 200, true);
        $this->assertRecorded($this->runGetRequest('/rendition', 'tokenDoesNotExist'), 'get-rendition-definition-collection', 401, true);
        $this->assertRecorded($this->runGetRequest('/rendition/thumbnail', self::WRITE_TOKEN), 'get-rendition-definition', 200, true);
        $this->assertRecorded($this->runGetRequest('/rendition/thumbnail', 'tokenDoesNotExist'), 'get-rendition-definition', 401, true);
        $this->assertRecorded($this->runGetRequest('/rendition/unknown', self::WRITE_TOKEN), 'get-rendition-definition', 404, true);
    }

    public function testLifeOfARendition(): void
    {
        $id = $this->createElementWithFile();
        $uri = sprintf('/%s/rendition/thumbnail', $id);

        $this->assertRecorded($this->put($id), 'put-element-rendition', 201);
        $this->assertRecorded($this->put($id), 'put-element-rendition', 204);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN), 'get-element-rendition', 200);
        $this->assertRecorded($this->runGetRequest('/'.$id.'/rendition', self::WRITE_TOKEN), 'get-element-rendition-collection', 200, true);
        $this->assertRecorded($this->runDeleteRequest($uri, self::NO_CAPABILITY_TOKEN), 'delete-element-rendition', 403, true);
        $this->assertRecorded($this->runDeleteRequest($uri, self::WRITE_TOKEN), 'delete-element-rendition', 204);
        $this->assertRecorded($this->runDeleteRequest($uri, self::WRITE_TOKEN), 'delete-element-rendition', 404, true);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN), 'get-element-rendition', 404, true);
    }

    public function testFailures(): void
    {
        $id = $this->createElementWithFile();
        $uri = sprintf('/%s/rendition/thumbnail', $id);

        $this->assertRecorded($this->put($id, name: 'thumbnail-small', content: str_repeat('a', 262145)), 'put-element-rendition', 400, true);
        $this->assertRecorded($this->put($id, 'tokenDoesNotExist'), 'put-element-rendition', 401, true);
        $this->assertRecorded($this->put($id, self::NO_CAPABILITY_TOKEN), 'put-element-rendition', 403, true);
        $this->assertRecorded($this->put($id, name: 'unknown'), 'put-element-rendition', 404, true);
        $this->assertRecorded($this->runGetRequest($uri, 'tokenDoesNotExist'), 'get-element-rendition', 401, true);
        $this->assertRecorded($this->runDeleteRequest($uri, 'tokenDoesNotExist'), 'delete-element-rendition', 401, true);
        $this->assertRecorded($this->runGetRequest('/'.$id.'/rendition', 'tokenDoesNotExist'), 'get-element-rendition-collection', 401, true);
        $this->assertRecorded($this->runGetRequest('/02IiNr0GQHMsdj5QkGaqAqfO8Nh08VPWUjn00/rendition', self::WRITE_TOKEN), 'get-element-rendition-collection', 404, true);
    }

    public function testConditionalAndRangeRequests(): void
    {
        $id = $this->createElementWithFile();
        $uri = sprintf('/%s/rendition/thumbnail', $id);
        $etag = $this->put($id)->getHeaderLine('ETag');
        $other = ['If-Match' => '"sha256:other"'];

        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN, ['Range' => 'bytes=0-3']), 'get-element-rendition', 206);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN, ['If-None-Match' => $etag]), 'get-element-rendition', 304);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN, ['Range' => 'bytes=abc']), 'get-element-rendition', 400, true);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN, $other), 'get-element-rendition', 412, true);
        $this->assertRecorded($this->runGetRequest($uri, self::WRITE_TOKEN, ['Range' => 'bytes=1000-2000']), 'get-element-rendition', 416, true);
        $this->assertRecorded($this->runUploadRequest('PUT', $uri, self::CONTENT, self::WRITE_TOKEN, ['Content-Type' => 'image/webp', ...$other]), 'put-element-rendition', 412, true);
        $this->assertRecorded($this->runDeleteRequest($uri, self::WRITE_TOKEN, $other), 'delete-element-rendition', 412, true);
    }

    public function testRequestingAMissingRendition(): void
    {
        $worker = 'example-renderer';
        $response = $this->runPutRequest('/worker/'.$worker, self::WORKER_ADMIN_TOKEN, ['name' => $worker, 'events' => ['delete'], 'types' => ['Data'], 'renditions' => ['thumbnail'], 'user' => self::RUNNER_ID]);
        $this->assertContains($response->getStatusCode(), [201, 204], (string) $response->getBody());
        try {
            $id = $this->createElementWithFile('Data');
            $this->assertRecorded($this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN), 'get-element-rendition', 202);

            $job = $this->getBody($this->runPostRequest('/worker/'.$worker.'/next', self::RUNNER_TOKEN, []));
            $this->runUploadRequest('PUT', '/'.$id.'/file', 'replaced file', self::WRITE_TOKEN, ['Content-Type' => 'text/plain']);
            $this->assertRecorded($this->put($id, $job['token']), 'put-element-rendition', 409, true);
        } finally {
            $this->runDeleteRequest('/worker/'.$worker, self::WORKER_ADMIN_TOKEN);
        }
    }
}
