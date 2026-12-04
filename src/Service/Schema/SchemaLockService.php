<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use Predis\Client as RedisClient;

/**
 * Serializes the creation and the changes of the schema of a type, so that concurrent first writes of a type result
 * in exactly one `Schema` node.
 *
 * The lock is a Redis key per type name which holds a random token. It expires on its own and is only released by its
 * owner. Callers which can't get the lock wait for it for a short time. Owners which work longer than the TTL, e.g.
 * because they call further databases after the write, extend the lock with {@see refresh()} in between.
 */
class SchemaLockService
{
    public const int TTL_IN_MILLISECONDS = 15000;
    public const int WAIT_IN_MILLISECONDS = 5000;
    private const int RETRY_DELAY_IN_MICROSECONDS = 25000;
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
        private int $waitInMilliseconds = self::WAIT_IN_MILLISECONDS,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if the lock is held by somebody
     *                     else for longer than the waiting time
     */
    public function acquire(string $name): ?string
    {
        $key = (string) $this->redisKeyFactory->getSchemaLockRedisKey($name);
        $token = bin2hex(random_bytes(16));
        $waitedInMicroseconds = 0;
        while (null === $this->redisClient->set($key, $token, 'PX', self::TTL_IN_MILLISECONDS, 'NX')) {
            if ($waitedInMicroseconds >= $this->waitInMilliseconds * 1000) {
                return null;
            }
            usleep(self::RETRY_DELAY_IN_MICROSECONDS);
            $waitedInMicroseconds += self::RETRY_DELAY_IN_MICROSECONDS;
        }

        return $token;
    }

    /**
     * Starts the TTL of the lock again.
     *
     * @return bool false if the lock expired and is free or held by somebody else
     */
    public function refresh(string $name, string $token): bool
    {
        $key = (string) $this->redisKeyFactory->getSchemaLockRedisKey($name);

        // 1 if the TTL was set, 0 otherwise
        return 1 === $this->redisClient->eval(self::REFRESH_SCRIPT, 1, $key, $token, (string) self::TTL_IN_MILLISECONDS);
    }

    public function release(string $name, string $token): void
    {
        $key = (string) $this->redisKeyFactory->getSchemaLockRedisKey($name);
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }
}
