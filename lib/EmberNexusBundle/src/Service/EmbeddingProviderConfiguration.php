<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

/**
 * Settings of one embedding provider, i.e. an HTTP API which turns texts into vectors in the request and response
 * format of OpenAI's `POST /v1/embeddings`.
 */
final readonly class EmbeddingProviderConfiguration
{
    public const int DEFAULT_BATCH_SIZE = 32;
    public const int DEFAULT_TIMEOUT_IN_SECONDS = 30;
    public const int DEFAULT_CONCURRENCY = 4;

    public function __construct(
        public string $name,
        public string $url,
        public string $model,
        public int $dimensions,
        public ?string $apiKey = null,
        public bool $sendDimensions = false,
        public bool $batch = true,
        public int $batchSize = self::DEFAULT_BATCH_SIZE,
        public int $timeoutInSeconds = self::DEFAULT_TIMEOUT_IN_SECONDS,
        public ?string $caFile = null,
        public int $concurrency = self::DEFAULT_CONCURRENCY,
    ) {
    }

    /**
     * Number of texts which are sent in one request.
     *
     * @return int<1, max>
     */
    public function getEffectiveBatchSize(): int
    {
        return $this->batch ? max(1, $this->batchSize) : 1;
    }

    /**
     * Number of requests which the background job sends at the same time.
     *
     * @return int<1, max>
     */
    public function getEffectiveConcurrency(): int
    {
        return max(1, $this->concurrency);
    }
}
