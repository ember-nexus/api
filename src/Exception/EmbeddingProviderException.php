<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Throwable;

/**
 * An embedding provider could not be reached or answered with an error or an invalid response.
 */
class EmbeddingProviderException extends RuntimeException
{
    public function __construct(
        string $message,
        private bool $rateLimited = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Whether the provider asked to slow down (HTTP 429), i.e. further requests are pointless for now.
     */
    public function isRateLimited(): bool
    {
        return $this->rateLimited;
    }
}
