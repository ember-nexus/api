<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Service\QueueService;
use App\Service\Schema\SchemaRuleService;
use App\Type\RabbitMQQueueType;
use App\Type\Worker\WorkerLifecycleEvent;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Takes the lifecycle events of a request and starts their matching: in the request, or deferred through the
 * matching queue, when the client asked for it (`Prefer: workers=deferred`) or the configuration says so. Failures
 * never fail the request, the write is persisted already: the event goes to the matching queue instead, and is logged
 * if even that fails.
 */
#[WithMonologChannel('worker')]
class WorkerEventEmitterService
{
    public function __construct(
        private WorkerMatchingService $workerMatchingService,
        private WorkerEngineService $workerEngineService,
        private WorkerPreferenceService $workerPreferenceService,
        private SchemaRuleService $schemaRuleService,
        private QueueService $queueService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private LoggerInterface $logger,
    ) {
    }

    public function emit(WorkerLifecycleEvent $event): void
    {
        if (!$this->workerEngineService->isAvailable()) {
            return;
        }
        $deferred = !$this->emberNexusConfiguration->getWorkers()->matchInRequest || $this->workerPreferenceService->isDeferredRequested();
        $userId = $this->schemaRuleService->getUserId();
        try {
            if (!$deferred) {
                $this->workerMatchingService->matchEvent($event, WorkerEngineService::MODE_ALL, $userId);

                return;
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Matching workers in the request failed, the event is matched later.', ['exception' => $throwable->getMessage()]);
            $this->publishForLaterMatching($event, $userId);

            return;
        }
        try {
            // workers which need the values before the write have to be matched now, the others can wait
            $this->workerMatchingService->matchEvent($event, WorkerEngineService::MODE_ONLY_PREVIOUS, $userId);
            if ($this->workerMatchingService->hasDeferredCandidates($event)) {
                $this->publishForLaterMatching($event, $userId);
                $this->workerPreferenceService->markApplied();
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Deferring the matching of workers failed.', ['exception' => $throwable->getMessage()]);
            $this->publishForLaterMatching($event, $userId);
        }
    }

    private function publishForLaterMatching(WorkerLifecycleEvent $event, ?string $userId): void
    {
        try {
            $this->queueService->publishEvent(RabbitMQQueueType::WORKER_MATCHING_QUEUE, [...$event->toMessage(), 'userId' => $userId]);
        } catch (Throwable $throwable) {
            $this->logger->error('The event of a worker could not be queued and is lost.', ['element' => $event->elementId->toString(), 'event' => $event->type, 'exception' => $throwable->getMessage()]);
        }
    }
}
