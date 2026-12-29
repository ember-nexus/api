<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Endpoint\Worker\WorkerTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

class IdempotencyKeyTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    private const string TOKEN = 'secret-token:1nc1pFdBO2QLYRMMvULgtQ';
    private const string OTHER_TOKEN = 'secret-token:M3WHIDj4q62EY0XiZFMLnv';

    /**
     * @return array<string, string>
     */
    private function createKeyHeader(): array
    {
        return ['Idempotency-Key' => sprintf('"%s"', bin2hex(random_bytes(16)))];
    }

    private function assertIsNotReplayed(ResponseInterface $response): void
    {
        $this->assertFalse($response->hasHeader('Idempotent-Replayed'));
    }

    private function assertIsReplayed(ResponseInterface $response): void
    {
        $this->assertSame(['true'], $response->getHeader('Idempotent-Replayed'));
    }

    public function testRepeatedPostCreatesOneElement(): void
    {
        $headers = $this->createKeyHeader();
        $data = ['type' => 'Data', 'data' => ['name' => 'idempotency']];

        $first = $this->runPostRequest('/', self::TOKEN, $data, $headers);
        $this->assertIsCreatedResponse($first);
        $this->assertIsNotReplayed($first);

        $second = $this->runPostRequest('/', self::TOKEN, $data, $headers);
        $this->assertIsCreatedResponse($second);
        $this->assertIsReplayed($second);
        $this->assertSame($first->getHeader('Location'), $second->getHeader('Location'));
    }

    public function testKeyCanNotBeUsedForAnotherRequest(): void
    {
        $headers = $this->createKeyHeader();

        $this->assertIsCreatedResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'Data', 'data' => ['name' => 'a']], $headers));
        $this->assertIsProblemResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'Data', 'data' => ['name' => 'b']], $headers), 422);
    }

    // changes the index of a user whose `ETag` other tests compare
    #[Group('serial')]
    public function testKeysAreScopedToTheUser(): void
    {
        $headers = $this->createKeyHeader();
        $data = ['type' => 'Data', 'data' => ['name' => 'idempotency']];

        $first = $this->runPostRequest('/', self::TOKEN, $data, $headers);
        $second = $this->runPostRequest('/', self::OTHER_TOKEN, $data, $headers);
        $this->assertIsCreatedResponse($second);
        $this->assertIsNotReplayed($second);
        $this->assertNotSame($first->getHeader('Location'), $second->getHeader('Location'));

        $this->runDeleteRequest($this->getUuidFromLocation($first), self::TOKEN);
        $this->runDeleteRequest($this->getUuidFromLocation($second), self::OTHER_TOKEN);
    }

    public function testRepeatedPatchWithIfMatchSucceeds(): void
    {
        $id = $this->createElement(self::TOKEN, 'before');
        $etag = $this->runGetRequest($id, self::TOKEN)->getHeaderLine('Etag');
        $headers = [...$this->createKeyHeader(), 'If-Match' => $etag];

        $this->assertNoContentResponse($this->runPatchRequest($id, self::TOKEN, ['name' => 'after'], $headers));
        $second = $this->runPatchRequest($id, self::TOKEN, ['name' => 'after'], $headers);
        $this->assertSame(204, $second->getStatusCode());
        $this->assertIsReplayed($second);
    }

    public function testRepeatedDeleteSucceeds(): void
    {
        $id = $this->createElement(self::TOKEN, 'delete me');
        $headers = $this->createKeyHeader();

        $this->assertIsDeletedResponse($this->runDeleteRequest($id, self::TOKEN, $headers));
        $second = $this->runDeleteRequest($id, self::TOKEN, $headers);
        $this->assertSame(204, $second->getStatusCode());
        $this->assertIsReplayed($second);
    }

    public function testRepeatedFileCreationSucceeds(): void
    {
        $id = $this->createElement(self::TOKEN, 'file');
        $headers = $this->createKeyHeader();

        $first = $this->runUploadRequest('POST', sprintf('/%s/file', $id), 'content', self::TOKEN, $headers);
        $this->assertSame(201, $first->getStatusCode());
        // without the key, the element would already have a file and the request would be answered with 409
        $second = $this->runUploadRequest('POST', sprintf('/%s/file', $id), 'content', self::TOKEN, $headers);
        $this->assertSame(201, $second->getStatusCode());
        $this->assertIsReplayed($second);
    }

    public function testReplayedUploadCreationHasTheSameCachingHeaders(): void
    {
        $id = $this->createElement(self::TOKEN, 'resumable');
        $headers = [...$this->createKeyHeader(), 'Upload-Complete' => '?0', 'Upload-Length' => '6000000'];
        // the smallest allowed chunk of an incomplete upload
        $content = str_repeat('a', 5 * 1024 * 1024);

        $first = $this->runUploadRequest('POST', sprintf('/%s/file', $id), $content, self::TOKEN, $headers);
        $this->assertSame(204, $first->getStatusCode(), (string) $first->getBody());
        $second = $this->runUploadRequest('POST', sprintf('/%s/file', $id), $content, self::TOKEN, $headers);
        $this->assertIsReplayed($second);
        foreach (['Cache-Control', 'Expires', 'Location', 'Upload-Offset'] as $header) {
            $this->assertNotSame('', $first->getHeaderLine($header), $header);
            $this->assertSame($first->getHeader($header), $second->getHeader($header), $header);
        }
    }

    public function testReplayHasTheEtagOfTheFirstResponse(): void
    {
        $name = $this->uniqueName('idem');
        $worker = ['name' => $name, 'events' => ['create'], 'types' => [$this->uniqueType('Idem')], 'user' => self::RUNNER_ID];
        $headers = $this->createKeyHeader();

        $first = $this->runRequest('PUT', '/worker/'.$name, self::ADMIN_TOKEN, $worker, $headers);
        $this->assertIsCreatedResponse($first);
        $this->assertNotSame('', $first->getHeaderLine('ETag'));

        $second = $this->runRequest('PUT', '/worker/'.$name, self::ADMIN_TOKEN, $worker, $headers);
        $this->assertIsReplayed($second);
        $this->assertSame($first->getHeader('ETag'), $second->getHeader('ETag'));

        $this->assertNoContentResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN));
    }

    public function testReplayHasEveryAppliedPreference(): void
    {
        $name = $this->uniqueName('idem');
        $type = $this->uniqueType('Idem');
        $this->defineWorker($name, $type, ['events' => ['delete']]);
        $id = $this->createTyped($type);
        $headers = [...$this->createKeyHeader(), 'Prefer' => 'orphans=reject, workers=deferred'];

        $first = $this->runDeleteRequest('/'.$id, self::WRITER_TOKEN, $headers);
        $second = $this->runDeleteRequest('/'.$id, self::WRITER_TOKEN, $headers);

        $this->assertIsReplayed($second);
        $this->assertSame('orphans=reject, workers=deferred', $first->getHeaderLine('Preference-Applied'));
        $this->assertSame($first->getHeaderLine('Preference-Applied'), $second->getHeaderLine('Preference-Applied'));

        $this->assertNoContentResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN));
    }

    public function testFailedRequestsDoNotUseUpTheKey(): void
    {
        $headers = $this->createKeyHeader();

        $this->assertIsProblemResponse($this->runPostRequest('/', self::TOKEN, ['data' => []], $headers), 400);
        $response = $this->runPostRequest('/', self::TOKEN, ['type' => 'Data'], $headers);
        $this->assertIsCreatedResponse($response);
        $this->assertIsNotReplayed($response);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKeyProvider(): array
    {
        return [
            'too short' => ['"short"'],
            'without quotes' => ['8e03978e-40d5-43e8-bc93-6894a57f9324'],
            'with parameter' => ['"8e03978e-40d5-43e8-bc93-6894a57f9324";a=1'],
        ];
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidKeyIsRejected(string $key): void
    {
        $this->assertIsProblemResponse($this->runPostRequest('/', self::TOKEN, ['type' => 'Data'], ['Idempotency-Key' => $key]), 400);
    }
}
