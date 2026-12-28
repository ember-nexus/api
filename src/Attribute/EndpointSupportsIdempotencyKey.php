<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * Marks a writing endpoint which honors the request header `Idempotency-Key`, see IdempotencyKeyControllerEventListener.
 * The CORS headers of the idempotency key are added automatically.
 *
 * Endpoints whose responses contain secrets (tokens, JWTs) or whose requests contain them (passwords) must not be
 * marked: responses are stored, and so is a hash of the request.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
readonly class EndpointSupportsIdempotencyKey
{
    /**
     * @param bool $fingerprintBody false for endpoints whose body is streamed, e.g. file uploads: it is not read to
     *                              compare requests, only the headers which describe it are
     */
    public function __construct(
        private bool $fingerprintBody = true,
    ) {
    }

    public function isBodyFingerprinted(): bool
    {
        return $this->fingerprintBody;
    }
}
