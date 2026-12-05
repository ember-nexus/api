<?php

declare(strict_types=1);

namespace App\Service\Embedding;

use App\Exception\EmbeddingProviderException;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use SplObjectStorage;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Turns texts into vectors with an embedding provider, i.e. an HTTP API in the format of OpenAI's `POST /v1/embeddings`:
 *
 * - Request: `{"model": "...", "input": ["text", ...], "encoding_format": "float"}`, plus `dimensions` if configured.
 *   Providers without batching get a single string as input.
 * - Response: `{"data": [{"index": 0, "embedding": [0.1, ...]}, ...]}`.
 *
 * Certificates are checked against the certificate bundle of the system, or the configured `caFile`.
 */
class EmbeddingProviderClient
{
    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Turns the texts into vectors with one request, e.g. for searches.
     *
     * @param list<string> $texts at most the batch size of the provider, all not empty
     *
     * @return list<list<float>> one vector per text, in the same order
     *
     * @throws EmbeddingProviderException
     */
    public function embed(EmbeddingProviderConfiguration $provider, array $texts): array
    {
        if ([] === $texts) {
            return [];
        }

        return $this->finishRequest($provider, $this->startRequest($provider, $texts, $provider->timeoutInSeconds), count($texts));
    }

    /**
     * Sends the requests of all jobs, at most `concurrency` requests per provider at the same time; requests of different
     * providers always run at the same time, so a slow provider does not delay the others.
     *
     * - After a provider rate limited a request (HTTP 429), its other requests are not sent anymore.
     * - With a deadline, requests are only started before it and end at it at the latest. A request which was cut short
     *   by the deadline counts as not sent.
     *
     * The texts of each job are at most the batch size of its provider and not empty. Returns the vectors or the error
     * of each job, by the index of the job; jobs which were not sent are missing.
     *
     * @param list<array{provider: EmbeddingProviderConfiguration, texts: list<string>}> $jobs
     *
     * @return array<int, list<list<float>>|EmbeddingProviderException>
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function embedConcurrently(array $jobs, ?int $deadline = null): array
    {
        /** @var array<string, list<int>> $waitingJobs */
        $waitingJobs = [];
        foreach ($jobs as $index => $job) {
            $waitingJobs[$job['provider']->name][] = $index;
        }
        /** @var array<string, int> $runningCount */
        $runningCount = array_fill_keys(array_keys($waitingJobs), 0);
        /** @var array<string, true> $rateLimited */
        $rateLimited = [];
        /** @var SplObjectStorage<ResponseInterface, array{index: int, cutByDeadline: bool}> $running */
        $running = new SplObjectStorage();
        $results = [];

        while (true) {
            foreach ($waitingJobs as $providerName => $indices) {
                while ([] !== $indices && !array_key_exists($providerName, $rateLimited)) {
                    $provider = $jobs[$indices[0]]['provider'];
                    if ($runningCount[$providerName] >= $provider->getEffectiveConcurrency()) {
                        break;
                    }
                    $remainingSeconds = null === $deadline ? null : $deadline - time();
                    if (null !== $remainingSeconds && $remainingSeconds <= 0) {
                        $indices = [];
                        break;
                    }
                    $index = array_shift($indices);
                    $maxDuration = null === $remainingSeconds ? $provider->timeoutInSeconds : min($provider->timeoutInSeconds, $remainingSeconds);
                    try {
                        $response = $this->startRequest($provider, $jobs[$index]['texts'], $maxDuration);
                    } catch (EmbeddingProviderException $exception) {
                        $results[$index] = $exception;
                        continue;
                    }
                    $running[$response] = ['index' => $index, 'cutByDeadline' => $maxDuration < $provider->timeoutInSeconds];
                    ++$runningCount[$providerName];
                }
                $waitingJobs[$providerName] = $indices;
            }
            if (0 === count($running)) {
                break;
            }

            foreach ($this->httpClient->stream($running) as $response => $chunk) {
                $timedOut = false;
                try {
                    if ($chunk->isTimeout()) {
                        $timedOut = true;
                        $response->cancel();
                    } elseif (!$chunk->isLast()) {
                        if ($chunk->isFirst()) {
                            // error statuses are handled by finishRequest(), they must not throw while streaming
                            $response->getHeaders(false);
                        }
                        continue;
                    }
                } catch (ExceptionInterface) {
                    // the request failed, finishRequest() reports why
                }
                ['index' => $index, 'cutByDeadline' => $cutByDeadline] = $running[$response];
                unset($running[$response]);
                $provider = $jobs[$index]['provider'];
                --$runningCount[$provider->name];
                try {
                    if ($timedOut) {
                        throw new EmbeddingProviderException(sprintf("Embedding provider '%s' did not answer within %d seconds.", $provider->name, $provider->timeoutInSeconds));
                    }
                    $results[$index] = $this->finishRequest($provider, $response, count($jobs[$index]['texts']));
                } catch (EmbeddingProviderException $exception) {
                    if ($exception->isRateLimited()) {
                        $rateLimited[$provider->name] = true;
                    }
                    $isTransportError = $timedOut || $exception->getPrevious() instanceof TransportExceptionInterface;
                    if (!($cutByDeadline && $isTransportError)) {
                        $results[$index] = $exception;
                    }
                }
                // start the next requests
                break;
            }
        }

        return $results;
    }

    /**
     * @param list<string> $texts
     *
     * @throws EmbeddingProviderException
     */
    private function startRequest(EmbeddingProviderConfiguration $provider, array $texts, int $maxDurationInSeconds): ResponseInterface
    {
        if (count($texts) > $provider->getEffectiveBatchSize()) {
            throw new EmbeddingProviderException(sprintf("Embedding provider '%s' accepts at most %d texts per request, got %d.", $provider->name, $provider->getEffectiveBatchSize(), count($texts)));
        }
        $body = [
            'model' => $provider->model,
            'input' => $provider->batch ? $texts : $texts[0],
            'encoding_format' => 'float',
        ];
        if ($provider->sendDimensions) {
            $body['dimensions'] = $provider->dimensions;
        }
        $options = [
            'json' => $body,
            'timeout' => $provider->timeoutInSeconds,
            'max_duration' => $maxDurationInSeconds,
            'headers' => ['Accept' => 'application/json'],
        ];
        if (null !== $provider->apiKey) {
            $options['auth_bearer'] = $provider->apiKey;
        }
        if (null !== $provider->caFile) {
            $options['cafile'] = $provider->caFile;
        }

        try {
            return $this->httpClient->request('POST', $provider->url, $options);
        } catch (ExceptionInterface $exception) {
            throw new EmbeddingProviderException(sprintf("Embedding provider '%s' could not be reached or answered with an invalid response: %s", $provider->name, $exception->getMessage()), false, $exception);
        }
    }

    /**
     * @return list<list<float>>
     *
     * @throws EmbeddingProviderException
     */
    private function finishRequest(EmbeddingProviderConfiguration $provider, ResponseInterface $response, int $expectedCount): array
    {
        try {
            $statusCode = $response->getStatusCode();
            if (429 === $statusCode) {
                throw new EmbeddingProviderException(sprintf("Embedding provider '%s' rate limited the request (HTTP 429).", $provider->name), true);
            }
            if ($statusCode < 200 || $statusCode >= 300) {
                throw new EmbeddingProviderException(sprintf("Embedding provider '%s' answered with HTTP %d: %s", $provider->name, $statusCode, substr($response->getContent(false), 0, 500)));
            }
            $data = $response->toArray(false);
        } catch (ExceptionInterface $exception) {
            throw new EmbeddingProviderException(sprintf("Embedding provider '%s' could not be reached or answered with an invalid response: %s", $provider->name, $exception->getMessage()), false, $exception);
        }

        return $this->parseVectors($provider, $data, $expectedCount);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<list<float>>
     *
     * @throws EmbeddingProviderException
     */
    private function parseVectors(EmbeddingProviderConfiguration $provider, array $data, int $expectedCount): array
    {
        $items = $data['data'] ?? null;
        if (!is_array($items) || count($items) !== $expectedCount) {
            throw new EmbeddingProviderException(sprintf("Embedding provider '%s' returned %s vectors, expected %d.", $provider->name, is_array($items) ? (string) count($items) : 'no', $expectedCount));
        }
        $vectors = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($items as $position => $item) {
            if (!is_array($item) || !is_array($item['embedding'] ?? null)) {
                throw new EmbeddingProviderException(sprintf("Embedding provider '%s' returned an invalid vector.", $provider->name));
            }
            $index = $item['index'] ?? $position;
            if (!is_int($index) || $index < 0 || $index >= $expectedCount || array_key_exists($index, $vectors)) {
                throw new EmbeddingProviderException(sprintf("Embedding provider '%s' returned an invalid index.", $provider->name));
            }
            $vector = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($item['embedding'] as $value) {
                if (!is_int($value) && !is_float($value)) {
                    throw new EmbeddingProviderException(sprintf("Embedding provider '%s' returned a vector which contains %s, expected numbers.", $provider->name, get_debug_type($value)));
                }
                $vector[] = (float) $value;
            }
            if (count($vector) !== $provider->dimensions) {
                throw new EmbeddingProviderException(sprintf("Embedding provider '%s' returned a vector with %d dimensions, expected %d.", $provider->name, count($vector), $provider->dimensions));
            }
            $vectors[$index] = $vector;
        }
        ksort($vectors);

        return array_values($vectors);
    }
}
