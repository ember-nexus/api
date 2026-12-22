<?php

declare(strict_types=1);

namespace App\Type\Jwt;

/**
 * One Ed25519 key of the key folder. The private part is only present if the folder holds it, keys which are only
 * there to verify have none.
 */
final readonly class JwtKey
{
    public function __construct(
        public string $kid,
        public string $publicKey,
        public ?string $secretKey = null,
    ) {
    }

    public function canSign(): bool
    {
        return null !== $this->secretKey;
    }
}
