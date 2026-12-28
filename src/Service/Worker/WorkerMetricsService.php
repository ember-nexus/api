<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\RedisPrefixType;
use Predis\Client as RedisClient;

/**
 * Counters of the outcomes of jobs by worker, kept in Redis, and the numbers of the queues, read when asked. Only the
 * dead letters, read when asked, see `GET /worker/<id|name>/queue`.
 */
class WorkerMetricsService
{
    public const string COMPLETED = 'completed';
    public const string FAILED = 'failed';
    public const string DECLINED = 'declined';
    public const string EXPIRED = 'expired';
    public const string DROPPED = 'dropped';
    public const string DEAD = 'dead';
    public const string MERGED = 'merged';
    public const array OUTCOMES = [self::COMPLETED, self::FAILED, self::DECLINED, self::EXPIRED, self::DROPPED, self::DEAD, self::MERGED];

    private const string COUNTED_SINCE = 'countedSince';

    public function __construct(
        private RedisClient $redisClient,
        private WorkerQueueService $workerQueueService,
    ) {
    }

    public function record(string $workerId, string $outcome): void
    {
        $key = RedisPrefixType::WORKERS_METRICS_JOBS->value.$workerId;
        $this->redisClient->hsetnx($key, self::COUNTED_SINCE, gmdate(DATE_ATOM));
        $this->redisClient->hincrby($key, $outcome, 1);
    }

    /**
     * @return array{jobs: array<string, int>, countedSince: string|null, queue: array<string, int>, dead: int, inProgress: int, locked: int}
     */
    public function get(string $workerId): array
    {
        $stored = $this->redisClient->hgetall(RedisPrefixType::WORKERS_METRICS_JOBS->value.$workerId);
        $jobs = [];
        foreach (self::OUTCOMES as $outcome) {
            $jobs[$outcome] = is_numeric($stored[$outcome] ?? null) ? (int) $stored[$outcome] : 0;
        }

        return [
            'jobs' => $jobs,
            'countedSince' => is_string($stored[self::COUNTED_SINCE] ?? null) ? $stored[self::COUNTED_SINCE] : null,
            'queue' => $this->workerQueueService->countJobs($workerId),
            'dead' => $this->workerQueueService->count(WorkerQueueService::getDeadQueueName($workerId)),
            'inProgress' => $this->redisClient->scard(RedisPrefixType::WORKERS_INPROGRESS->value.$workerId),
            'locked' => $this->redisClient->scard(RedisPrefixType::WORKERS_LOCKED->value.$workerId),
        ];
    }
}
