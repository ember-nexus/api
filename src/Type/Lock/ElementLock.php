<?php

declare(strict_types=1);

namespace App\Type\Lock;

use App\Type\Uuid;

/**
 * A write lock on one element, depth 0: it protects the element itself (and its file), not its descendants.
 *
 * @param string      $token     `opaquelocktoken:…`, the secret which clients send in the `If` header to write
 * @param string|null $owner     free text which the client sent to describe the lock, shown to everyone who sees the lock
 * @param int         $expiresAt unix timestamp
 */
final readonly class ElementLock
{
    public const string TOKEN_PREFIX = 'opaquelocktoken:';

    public function __construct(
        public string $token,
        public Uuid $userId,
        public LockScope $scope,
        public ?string $owner,
        public int $timeoutInSeconds,
        public int $expiresAt,
    ) {
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function getRemainingSeconds(int $now): int
    {
        return max(0, $this->expiresAt - $now);
    }

    /**
     * @return array{token: string, userId: string, scope: string, owner: string|null, timeout: int, expiresAt: int}
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'userId' => $this->userId->toString(),
            'scope' => $this->scope->value,
            'owner' => $this->owner,
            'timeout' => $this->timeoutInSeconds,
            'expiresAt' => $this->expiresAt,
        ];
    }

    public function withExpiration(int $timeoutInSeconds, int $expiresAt): self
    {
        return new self($this->token, $this->userId, $this->scope, $this->owner, $timeoutInSeconds, $expiresAt);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @psalm-suppress MixedAssignment
     */
    public static function tryFromArray(array $data): ?self
    {
        $token = $data['token'] ?? null;
        $userId = $data['userId'] ?? null;
        $rawScope = $data['scope'] ?? null;
        $scope = is_string($rawScope) ? LockScope::tryFrom($rawScope) : null;
        $owner = $data['owner'] ?? null;
        $timeout = $data['timeout'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;
        if (!is_string($token) || !is_string($userId) || null === $scope || !(null === $owner || is_string($owner)) || !is_int($timeout) || !is_int($expiresAt)) {
            return null;
        }

        return new self($token, Uuid::fromString($userId), $scope, $owner, $timeout, $expiresAt);
    }
}
