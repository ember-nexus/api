<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\RedisPrefixType;
use Monolog\Attribute\WithMonologChannel;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes what a deleted worker leaves behind outside of the databases: its queues and its keys in Redis. The ids of
 * deleted workers are remembered for a while and cleaned up repeatedly by `cron:worker-jobs`, because RabbitMQ may not
 * be reachable during the deletion, and because requests and commands which still know the worker can create its queues
 * again.
 */
#[WithMonologChannel('worker')]
class WorkerCleanupService
{
    public const int RETENTION_IN_SECONDS = 3600;

    public function __construct(
        private RedisClient $redisClient,
        private WorkerQueueService $workerQueueService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never fails: the worker is deleted already, what can't be removed now is removed later.
     */
    public function workerDeleted(string $workerId): void
    {
        $this->redisClient->zadd(RedisPrefixType::WORKERS_DELETED->value, [$workerId => time()]);
        $this->tryToClean($workerId);
    }

    /**
     * A worker was created with this id, its queues must not be removed anymore.
     */
    public function workerCreated(string $workerId): void
    {
        $this->redisClient->zrem(RedisPrefixType::WORKERS_DELETED->value, $workerId);
    }

    /**
     * @return list<string> the ids of the workers which were deleted recently
     */
    public function getDeletedWorkerIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->redisClient->zrange(RedisPrefixType::WORKERS_DELETED->value, 0, -1);

        return $ids;
    }

    /**
     * Cleans up a deleted worker again. It is forgotten once that succeeds after the retention time.
     */
    public function cleanDeletedWorker(string $workerId): void
    {
        $deletedAt = (int) $this->redisClient->zscore(RedisPrefixType::WORKERS_DELETED->value, $workerId);
        if ($this->tryToClean($workerId) && $deletedAt + self::RETENTION_IN_SECONDS < time()) {
            $this->redisClient->zrem(RedisPrefixType::WORKERS_DELETED->value, $workerId);
        }
    }

    private function tryToClean(string $workerId): bool
    {
        try {
            // Redis first, it does not depend on RabbitMQ
            $this->deleteKeys($workerId);
            $this->workerQueueService->deleteWorkerQueues($workerId);
        } catch (Throwable $throwable) {
            $this->logger->warning('A deleted worker could not be cleaned up, it is tried again later.', ['worker' => $workerId, 'exception' => $throwable->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * The marks of waiting jobs have to go, so that a worker which is created with the same id does not merge events
     * into jobs which do not exist. The state of jobs is removed once their reminders come back.
     */
    private function deleteKeys(string $workerId): void
    {
        $cursor = '0';
        do {
            /** @var array{0: string, 1: list<string>} $result */
            $result = $this->redisClient->scan($cursor, ['MATCH' => RedisPrefixType::WORKERS_PENDING->value.$workerId.':*', 'COUNT' => 1000]);
            [$cursor, $keys] = $result;
            if ([] !== $keys) {
                $this->redisClient->del($keys);
            }
        } while ('0' !== $cursor);
        $this->redisClient->del([RedisPrefixType::WORKERS_INPROGRESS->value.$workerId, RedisPrefixType::WORKERS_LOCKED->value.$workerId, RedisPrefixType::WORKERS_METRICS_JOBS->value.$workerId]);
    }
}
