<?php

declare(strict_types=1);

namespace EmberNexusBundle\Service;

/**
 * Settings of the JWTs which the API issues, the configuration key `jwt`. The keys themselves live in a fixed folder,
 * see `App\Service\Jwt\JwtKeyService`.
 */
final readonly class JwtConfiguration
{
    public const string DEFAULT_ISSUER = 'ember-nexus';

    /**
     * @param string|null $signingKid kid of the key which signs new JWTs; without it no JWT is issued, existing ones can still be verified
     */
    public function __construct(
        public ?string $signingKid = null,
        public string $issuer = self::DEFAULT_ISSUER,
    ) {
    }
}
