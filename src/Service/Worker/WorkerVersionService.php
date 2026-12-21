<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\RedisPrefixType;
use Predis\Client as RedisClient;

/**
 * The version of the set of workers, a counter in Redis which is incremented whenever a worker or one of its `RUNS_AS`
 * relations is created, changed or deleted. Processes compare it with the version of their copy of the workers (in the
 * Go extension, see lib/Workers) and load the workers again if it differs. A missing key, e.g. after Redis was reset,
 * counts as version 0, which differs from every version a process has seen before.
 */
class WorkerVersionService
{
    public function __construct(
        private RedisClient $redisClient,
    ) {
    }

    public function getVersion(): int
    {
        return (int) $this->redisClient->get(RedisPrefixType::WORKERS_RULES_VERSION->value);
    }

    public function increment(): int
    {
        return $this->redisClient->incr(RedisPrefixType::WORKERS_RULES_VERSION->value);
    }
}
