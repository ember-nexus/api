<?php

declare(strict_types=1);

namespace App\Security;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Type\RedisPrefixType;
use App\Type\Uuid;
use App\Type\Worker\JobScope;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class AuthProvider
{
    private bool $isAnonymous;
    private Uuid $userId;
    private ?Uuid $tokenId = null;
    private ?string $hashedToken = null;
    private ?JobScope $jobScope = null;
    /**
     * @var list<string>
     */
    private array $tokenCapabilities = [];

    public function __construct(
        private ParameterBagInterface $bag,
        private TokenGenerator $tokenGenerator,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        $anonymousUserId = $this->bag->get('anonymousUserUUID');
        if (!is_string($anonymousUserId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('anonymousUserUUID must be set to a valid UUID');
        }
        $this->userId = Uuid::fromString($anonymousUserId);
        $this->isAnonymous = true;
    }

    public function getRedisTokenKeyFromHashedToken(string $hashedToken): string
    {
        return sprintf(
            '%s%s',
            RedisPrefixType::TOKEN->value,
            $hashedToken
        );
    }

    public function getRedisTokenKeyFromRawToken(string $rawToken): string
    {
        return $this->getRedisTokenKeyFromHashedToken($this->tokenGenerator->hashToken($rawToken));
    }

    /**
     * @param list<string> $tokenCapabilities capabilities which were requested when the token was issued
     */
    public function setUserAndToken(
        Uuid $userId,
        ?Uuid $tokenId = null,
        ?string $hashedToken = null,
        bool $isAnonymous = false,
        array $tokenCapabilities = [],
    ): static {
        $this->userId = $userId;
        $this->tokenId = $tokenId;
        $this->hashedToken = $hashedToken;
        $this->isAnonymous = $isAnonymous;
        $this->tokenCapabilities = $tokenCapabilities;

        return $this;
    }

    /**
     * Marks the request as made with the JWT of a job, see {@see JobScope}.
     */
    public function setJobScope(?JobScope $jobScope): static
    {
        $this->jobScope = $jobScope;

        return $this;
    }

    /**
     * The job of the request, null for requests which were not authenticated with the JWT of a job.
     */
    public function getJobScope(): ?JobScope
    {
        return $this->jobScope;
    }

    public function isAnonymous(): bool
    {
        return $this->isAnonymous;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getHashedToken(): ?string
    {
        return $this->hashedToken;
    }

    /**
     * Capabilities of the current token, as set at issuance. Empty without token. Not the same as the effective
     * capabilities of the request, see {@see \App\Service\CapabilityService}.
     *
     * @return list<string>
     */
    public function getTokenCapabilities(): array
    {
        return $this->tokenCapabilities;
    }

    public function getTokenId(): ?Uuid
    {
        return $this->tokenId;
    }
}
