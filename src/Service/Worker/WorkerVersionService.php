<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\RedisPrefixType;
use Predis\Client as RedisClient;

/**
 * The version of the set of workers, a counter in Redis which is incremented whenever a worker or one of its `RUNS_AS`
 * relations is created, changed or deleted. Processes compare it with the version of their copy of the workers (in the
 * Go extension, see lib/Workers) and load the workers again if it differs. A missing counter, e.g. after Redis was
 * reset, starts at the current time: starting at zero would reach versions again which processes have seen already,
 * and they would keep their outdated copy.
 */
class WorkerVersionService
{
    public function __construct(
        private RedisClient $redisClient,
    ) {
    }

    public function getVersion(): int
    {
        $version = $this->redisClient->get(RedisPrefixType::WORKERS_RULES_VERSION->value);
        if (null === $version) {
            $this->initialize();
            $version = $this->redisClient->get(RedisPrefixType::WORKERS_RULES_VERSION->value);
        }

        return (int) $version;
    }

    public function increment(): int
    {
        $this->initialize();

        return $this->redisClient->incr(RedisPrefixType::WORKERS_RULES_VERSION->value);
    }

    private function initialize(): void
    {
        $this->redisClient->setnx(RedisPrefixType::WORKERS_RULES_VERSION->value, (string) (int) (microtime(true) * 1000.0));
    }
}
