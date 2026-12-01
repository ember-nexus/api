<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use App\Type\Uuid;
use Predis\Client as RedisClient;

/**
 * Held while a migration is run, so that it is never run twice at the same time.
 *
 * The lock is a Redis key with a random token. Steps like index builds can take long, so the runner refreshes the
 * expiry after every step; a crashed runner loses the lock when it expires.
 */
class MigrationLockService
{
    public const int TTL_IN_MILLISECONDS = 900_000;
    /** sets a new TTL only if the key still holds the token of the caller, in one step */
    private const string REFRESH_SCRIPT = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then
            return redis.call('pexpire', KEYS[1], ARGV[2])
        end
        return 0
        LUA;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if the migration is locked already
     */
    public function acquire(Uuid $migrationId): ?string
    {
        $token = bin2hex(random_bytes(16));
        $result = $this->redisClient->set($this->getKey($migrationId), $token, 'PX', self::TTL_IN_MILLISECONDS, 'NX');

        return null === $result ? null : $token;
    }

    /**
     * Starts the TTL of the lock again, as long as the caller still holds it.
     *
     * @return bool false if the lock expired and is free or held by somebody else
     */
    public function refresh(Uuid $migrationId, string $token): bool
    {
        // 1 if the TTL was set, 0 otherwise
        return 1 === $this->redisClient->eval(self::REFRESH_SCRIPT, 1, $this->getKey($migrationId), $token, (string) self::TTL_IN_MILLISECONDS);
    }

    /**
     * @return bool whether the caller with the token still holds the lock
     */
    public function isHeldBy(Uuid $migrationId, string $token): bool
    {
        return $this->redisClient->get($this->getKey($migrationId)) === $token;
    }

    public function isLocked(Uuid $migrationId): bool
    {
        return null !== $this->redisClient->get($this->getKey($migrationId));
    }

    public function release(Uuid $migrationId, string $token): void
    {
        $key = $this->getKey($migrationId);
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }

    private function getKey(Uuid $migrationId): string
    {
        return (string) $this->redisKeyFactory->getMigrationLockRedisKey($migrationId->toString());
    }
}
