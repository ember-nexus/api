<?php

declare(strict_types=1);

namespace App\Type;

/**
 * What is stored for an idempotency key. Without a status, the request is still being processed.
 */
readonly class IdempotencyRecord
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        private string $fingerprint,
        private ?int $status = null,
        private array $headers = [],
        private string $body = '',
    ) {
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function isCompleted(): bool
    {
        return null !== $this->status;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}
