<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Embedding;

use App\Exception\EmbeddingProviderException;
use App\Service\Embedding\EmbeddingProviderClient;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
#[Small]
#[CoversClass(EmbeddingProviderClient::class)]
class EmbeddingProviderClientTest extends TestCase
{
    private function provider(bool $batch = true, ?string $apiKey = null, bool $sendDimensions = false, ?string $caFile = null, string $name = 'test', int $concurrency = 4): EmbeddingProviderConfiguration
    {
        return new EmbeddingProviderConfiguration(
            name: $name,
            url: sprintf('https://%s.example.com/v1/embeddings', 'test' === $name ? 'embeddings' : $name),
            model: 'small-model',
            dimensions: 2,
            apiKey: $apiKey,
            sendDimensions: $sendDimensions,
            batch: $batch,
            batchSize: 4,
            timeoutInSeconds: 7,
            caFile: $caFile,
            concurrency: $concurrency,
        );
    }

    /**
     * @param list<array{index?: int, embedding: mixed}> $data
     */
    private function response(array $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode(['object' => 'list', 'data' => $data], JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }

    public function testBatchRequestFormatAndVectorsInTheOrderOfTheIndices(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return $this->response([['index' => 1, 'embedding' => [3, 4.5]], ['index' => 0, 'embedding' => [1.0, 2.0]]]);
        });

        $vectors = (new EmbeddingProviderClient($client))->embed($this->provider(apiKey: 'secret'), ['first', 'second']);

        $this->assertSame([[1.0, 2.0], [3.0, 4.5]], $vectors);
        $this->assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://embeddings.example.com/v1/embeddings', $url);
        $this->assertSame(['model' => 'small-model', 'input' => ['first', 'second'], 'encoding_format' => 'float'], json_decode($options['body'], true));
        $this->assertContains('Authorization: Bearer secret', $options['headers']);
        $this->assertEqualsWithDelta(7.0, $options['timeout'], 0.001);
        $this->assertEqualsWithDelta(7.0, $options['max_duration'], 0.001);
    }

    public function testSingleTextProvidersGetAStringAndDimensionsAreSentIfConfigured(): void
    {
        $body = null;
        $options = null;
        $client = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$body, &$options): MockResponse {
            $body = json_decode($requestOptions['body'], true);
            $options = $requestOptions;

            return $this->response([['embedding' => [1, 2]]]);
        });

        (new EmbeddingProviderClient($client))->embed($this->provider(batch: false, sendDimensions: true, caFile: '/certs/ca.pem'), ['only']);

        $this->assertSame(['model' => 'small-model', 'input' => 'only', 'encoding_format' => 'float', 'dimensions' => 2], $body);
        $this->assertSame('/certs/ca.pem', $options['cafile']);
        $this->assertNotContains('Authorization: Bearer secret', $options['headers']);
    }

    public function testNoTextsNeedNoRequest(): void
    {
        $client = new MockHttpClient(function (): MockResponse {
            $this->fail('No request expected.');
        });

        $this->assertSame([], (new EmbeddingProviderClient($client))->embed($this->provider(), []));
    }

    public function testMoreTextsThanTheBatchSizeAreRejected(): void
    {
        $this->expectException(EmbeddingProviderException::class);
        (new EmbeddingProviderClient(new MockHttpClient()))->embed($this->provider(batch: false), ['a', 'b']);
    }

    public function testRateLimitsAreReported(): void
    {
        $client = new MockHttpClient(new MockResponse('{"error":"slow down"}', ['http_code' => 429]));
        try {
            (new EmbeddingProviderClient($client))->embed($this->provider(), ['a']);
            $this->fail('Exception expected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertTrue($exception->isRateLimited());
        }
    }

    public function testTransportErrorsAreWrapped(): void
    {
        $client = new MockHttpClient(function (): MockResponse {
            throw new TransportException('connection refused');
        });
        try {
            (new EmbeddingProviderClient($client))->embed($this->provider(), ['a']);
            $this->fail('Exception expected.');
        } catch (EmbeddingProviderException $exception) {
            $this->assertFalse($exception->isRateLimited());
            $this->assertStringContainsString('connection refused', $exception->getMessage());
        }
    }

    public static function invalidResponseProvider(): array
    {
        return [
            'server error' => [new MockResponse('{"error":"boom"}', ['http_code' => 500]), 'HTTP 500'],
            'no json' => [new MockResponse('<html>', ['http_code' => 200]), 'invalid response'],
            'too few vectors' => [new MockResponse('{"data":[]}'), 'returned 0 vectors, expected 1'],
            'no data' => [new MockResponse('{"result":[]}'), 'returned no vectors'],
            'wrong dimensions' => [new MockResponse('{"data":[{"index":0,"embedding":[1,2,3]}]}'), 'with 3 dimensions, expected 2'],
            'no numbers' => [new MockResponse('{"data":[{"index":0,"embedding":["1",2]}]}'), 'contains string'],
            'invalid index' => [new MockResponse('{"data":[{"index":5,"embedding":[1,2]}]}'), 'invalid index'],
            'no vector' => [new MockResponse('{"data":[{"index":0}]}'), 'invalid vector'],
        ];
    }

    #[DataProvider('invalidResponseProvider')]
    public function testInvalidResponsesAreRejected(MockResponse $response, string $message): void
    {
        $this->expectException(EmbeddingProviderException::class);
        $this->expectExceptionMessage($message);

        (new EmbeddingProviderClient(new MockHttpClient($response)))->embed($this->provider(), ['a']);
    }

    /**
     * A response whose body is produced lazily, so that the log shows when a request started and when it finished.
     *
     * @param list<string> $log
     */
    private function loggedResponse(string $name, array &$log, float $value = 1.0): MockResponse
    {
        $log[] = 'start '.$name;
        $body = (static function () use ($name, &$log, $value): Generator {
            yield json_encode(['data' => [['index' => 0, 'embedding' => [$value, $value]]]], JSON_THROW_ON_ERROR);
            $log[] = 'finish '.$name;
        })();

        return new MockResponse($body);
    }

    public function testRequestsOfAProviderAreLimitedByItsConcurrency(): void
    {
        $log = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$log): MockResponse {
            return $this->loggedResponse(json_decode($options['body'], true)['input'][0], $log);
        });
        $sequential = $this->provider(concurrency: 1);

        $results = (new EmbeddingProviderClient($client))->embedConcurrently([
            ['provider' => $sequential, 'texts' => ['a']],
            ['provider' => $sequential, 'texts' => ['b']],
        ]);

        $this->assertSame([0 => [[1.0, 1.0]], 1 => [[1.0, 1.0]]], $results);
        $this->assertSame(['start a', 'finish a', 'start b', 'finish b'], $log);
    }

    public function testRequestsOfDifferentProvidersRunAtTheSameTime(): void
    {
        $log = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$log): MockResponse {
            return $this->loggedResponse(json_decode($options['body'], true)['input'][0], $log, 'https://other.example.com/v1/embeddings' === $url ? 2.0 : 1.0);
        });

        $results = (new EmbeddingProviderClient($client))->embedConcurrently([
            ['provider' => $this->provider(concurrency: 1), 'texts' => ['a']],
            ['provider' => $this->provider(name: 'other', concurrency: 1), 'texts' => ['b']],
        ]);

        $this->assertSame([0 => [[1.0, 1.0]], 1 => [[2.0, 2.0]]], $results);
        $this->assertSame(['start a', 'start b'], array_slice($log, 0, 2));
    }

    public function testAProviderWhichRateLimitsGetsNoFurtherRequestsButOtherProvidersDo(): void
    {
        $urls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;
            if ('https://embeddings.example.com/v1/embeddings' === $url) {
                return new MockResponse('{"error":"slow down"}', ['http_code' => 429]);
            }

            return $this->response([['index' => 0, 'embedding' => [1, 2]]]);
        });
        $limited = $this->provider(concurrency: 1);
        $other = $this->provider(name: 'other', concurrency: 1);

        $results = (new EmbeddingProviderClient($client))->embedConcurrently([
            ['provider' => $limited, 'texts' => ['a']],
            ['provider' => $limited, 'texts' => ['b']],
            ['provider' => $other, 'texts' => ['c']],
            ['provider' => $other, 'texts' => ['d']],
        ]);

        $this->assertSame([0, 2, 3], array_keys($results), 'the second request of the rate limited provider is not sent');
        $this->assertInstanceOf(EmbeddingProviderException::class, $results[0]);
        $this->assertTrue($results[0]->isRateLimited());
        $this->assertSame([[1.0, 2.0]], $results[3]);
        $this->assertCount(1, array_filter($urls, static fn (string $url): bool => 'https://embeddings.example.com/v1/embeddings' === $url));
    }

    public function testNoRequestsAreStartedAfterTheDeadline(): void
    {
        $client = new MockHttpClient(function (): MockResponse {
            $this->fail('No request expected.');
        });

        $this->assertSame([], (new EmbeddingProviderClient($client))->embedConcurrently([['provider' => $this->provider(), 'texts' => ['a']]], time() - 1));
    }

    public function testRequestsEndAtTheDeadlineAndCountAsNotSent(): void
    {
        $options = null;
        $client = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('', ['error' => 'max duration reached']);
        });

        $results = (new EmbeddingProviderClient($client))->embedConcurrently([['provider' => $this->provider(), 'texts' => ['a']]], time() + 3);

        $this->assertSame([], $results);
        $this->assertLessThanOrEqual(3.0, $options['max_duration']);
        $this->assertEqualsWithDelta(7.0, $options['timeout'], 0.001);
    }

    public function testTransportErrorsAndTimeoutsFailTheirJob(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['error' => 'connection refused']),
            // an empty chunk is a timeout
            new MockResponse(['']),
        ]);
        $provider = $this->provider(concurrency: 1);

        $results = (new EmbeddingProviderClient($client))->embedConcurrently([
            ['provider' => $provider, 'texts' => ['a']],
            ['provider' => $provider, 'texts' => ['b']],
        ]);

        $this->assertInstanceOf(EmbeddingProviderException::class, $results[0]);
        $this->assertStringContainsString('connection refused', $results[0]->getMessage());
        $this->assertInstanceOf(EmbeddingProviderException::class, $results[1]);
        $this->assertStringContainsString('did not answer within 7 seconds', $results[1]->getMessage());
    }
}
