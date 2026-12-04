<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client423LockedException;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use Predis\Client as RedisClient;

/**
 * Blocks the writes of elements of one type while the databases of the type are prepared for its schema, i.e. while a
 * schema is saved together with its immediate database changes and while a migration of the type runs.
 *
 * Clients which write an element of a locked type get a `423 Locked` and repeat the request later. Writes of the API
 * itself (schemas, revisions, migrations, backups) are not affected, they don't check the lock.
 *
 * The lock is a Redis key per type name which holds a random token. It expires on its own, so a crashed owner blocks
 * the type for one TTL at most, and it is only released or refreshed by its owner.
 */
class TypeWriteLockService
{
    public const int SCHEMA_SAVE_TTL_IN_MILLISECONDS = 30_000;
    public const int MIGRATION_TTL_IN_MILLISECONDS = MigrationLockService::TTL_IN_MILLISECONDS;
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
        private Client423LockedExceptionFactory $client423LockedExceptionFactory,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if the type is locked already
     */
    public function acquire(string $type, int $ttlInMilliseconds): ?string
    {
        $token = bin2hex(random_bytes(16));
        $result = $this->redisClient->set($this->getKey($type), $token, 'PX', $ttlInMilliseconds, 'NX');

        return null === $result ? null : $token;
    }

    /**
     * @return bool false if the lock expired and is free or held by somebody else
     */
    public function refresh(string $type, string $token, int $ttlInMilliseconds): bool
    {
        // 1 if the TTL was set, 0 otherwise
        return 1 === $this->redisClient->eval(self::REFRESH_SCRIPT, 1, $this->getKey($type), $token, (string) $ttlInMilliseconds);
    }

    public function release(string $type, string $token): void
    {
        $key = $this->getKey($type);
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }

    public function isLocked(string $type): bool
    {
        return null !== $this->redisClient->get($this->getKey($type));
    }

    /**
     * @throws Client423LockedException
     */
    public function assertNotLocked(string $type): void
    {
        if ($this->isLocked($type)) {
            throw $this->client423LockedExceptionFactory->createFromLockedType($type);
        }
    }

    private function getKey(string $type): string
    {
        return (string) $this->redisKeyFactory->getTypeWriteLockRedisKey($type);
    }
}
