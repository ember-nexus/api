<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\RedisPrefixType;
use App\Type\Uuid;
use App\Type\Worker\WorkerDefinition;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use Monolog\Attribute\WithMonologChannel;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Throwable;

use function Safe\strtotime;

/**
 * Creates the job messages for the workers which matched: merges them with jobs of the same worker and element which
 * wait already, and publishes the rest to the queue of the worker.
 */
#[WithMonologChannel('worker')]
class WorkerJobEnqueueService
{
    public function __construct(
        private RedisClient $redisClient,
        private WorkerQueueService $workerQueueService,
        private WorkerMetricsService $workerMetricsService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The key which marks that a job waits for the element. Deletions have their own one: merged into a waiting job of
     * an earlier event they would be lost, as that job is dropped once the element is gone.
     */
    public static function getPendingKey(string $workerId, string $elementId, string $event): string
    {
        $key = RedisPrefixType::WORKERS_PENDING->value.$workerId.':'.$elementId;

        return WorkerDefinition::EVENT_POST_DELETE === $event ? $key.':delete' : $key;
    }

    /**
     * @param array{elementId: string, elementType: string, event: string, changes: list<string>, file?: array<string, mixed>|null} $source
     * @param list<array{workerId: string, candidates: list<string>}>                                                               $matches
     *
     * @return list<string> the ids of the jobs which were created, jobs which were merged are not part of them
     */
    public function enqueue(array $source, array $matches, string $priority = WorkersConfiguration::PRIORITY_NORMAL): array
    {
        $jobIds = [];
        foreach ($matches as $match) {
            $jobId = $this->enqueueForWorker($source, $match['workerId'], $match['candidates'], $priority);
            if (null !== $jobId) {
                $jobIds[] = $jobId;
            }
        }

        return $jobIds;
    }

    /**
     * @param array{elementId: string, elementType: string, event: string, changes: list<string>, file?: array<string, mixed>|null} $source
     * @param list<string>                                                                                                          $candidates
     *
     * @return string|null the id of the new job, null if it was merged with a waiting job
     */
    public function enqueueForWorker(array $source, string $workerId, array $candidates, string $priority = WorkersConfiguration::PRIORITY_NORMAL, ?string $definedAt = null): ?string
    {
        $jobId = Uuid::generate()->toString();
        $pendingKey = self::getPendingKey($workerId, $source['elementId'], $source['event']);
        $startWindow = $this->emberNexusConfiguration->getWorkers()->startWindowInSeconds;
        $created = $this->redisClient->set($pendingKey, $jobId, 'EX', $startWindow, 'NX');
        if (null === $created) {
            $this->logger->debug('A job was merged with a waiting one.', ['worker' => $workerId, 'element' => $source['elementId']]);
            $this->workerMetricsService->record($workerId, WorkerMetricsService::MERGED);

            return null;
        }
        try {
            $this->workerQueueService->publishJob($workerId, $priority, [
                'jobId' => $jobId,
                'workerId' => $workerId,
                'elementId' => $source['elementId'],
                'elementType' => $source['elementType'],
                'event' => ['type' => $source['event'], 'changes' => $source['changes']],
                'priority' => $priority,
                'attempt' => 1,
                'definedAt' => gmdate('Y-m-d\TH:i:s\Z', null === $definedAt ? time() : strtotime($definedAt)),
                'candidates' => $candidates,
            ]);
        } catch (Throwable $throwable) {
            // without the job nobody clears the key, and later events would be merged into a job which does not exist
            $this->redisClient->del($pendingKey);
            throw $throwable;
        }

        return $jobId;
    }
}
