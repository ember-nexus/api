<?php

declare(strict_types=1);

namespace App\Service\Jwt;

use App\Type\RedisPrefixType;
use Predis\Client as RedisClient;

/**
 * The kill switches of JWTs, which are Redis keys: `jwt:kill:all` rejects all JWTs and prevents issuing new ones,
 * `jwt:kill:kid:<kid>` rejects the JWTs which were signed with the key. They are read on every verification and never
 * cached, so setting one takes effect immediately. Unlike rotating keys they revoke at once; set them with e.g.
 * `redis-cli SET jwt:kill:all 1` and remove them again with `DEL`.
 */
class JwtKillSwitchService
{
    public function __construct(
        private RedisClient $redisClient,
    ) {
    }

    public function isEverythingKilled(): bool
    {
        return 0 !== $this->redisClient->exists(RedisPrefixType::JWT_KILL_ALL->value);
    }

    public function isKidKilled(string $kid): bool
    {
        return 0 !== $this->redisClient->exists(RedisPrefixType::JWT_KILL_KID->value.$kid);
    }
}
