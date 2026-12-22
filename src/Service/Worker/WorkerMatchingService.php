<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Service\ElementManager;
use App\Service\Schema\SchemaRuleService;
use App\Type\Uuid;
use App\Type\Worker\WorkerDefinition;
use App\Type\Worker\WorkerLifecycleEvent;
use stdClass;

/**
 * Decides which workers get a job for a lifecycle event and creates the jobs.
 */
class WorkerMatchingService
{
    public function __construct(
        private WorkerEngineService $workerEngineService,
        private WorkerJobEnqueueService $workerJobEnqueueService,
        private SchemaRuleService $schemaRuleService,
        private ElementManager $elementManager,
    ) {
    }

    /**
     * Matches the event with the values of the request, as it happens in the request.
     *
     * @return list<string> the ids of the created jobs
     */
    public function matchEvent(WorkerLifecycleEvent $event, string $mode, ?string $userId = null): array
    {
        $version = $this->workerEngineService->getCurrentVersion();
        $probe = $this->workerEngineService->match($version, $event->type, $event->elementType, $mode, [], true);
        if (!$probe['hasCandidates']) {
            return [];
        }
        $result = $this->workerEngineService->match($version, $event->type, $event->elementType, $mode, $this->buildParameters($event, $userId));

        return $this->workerJobEnqueueService->enqueue($event->toMessage(), $result['matches']);
    }

    /**
     * Whether a later matching has anything to do for the event.
     */
    public function hasDeferredCandidates(WorkerLifecycleEvent $event): bool
    {
        return $this->workerEngineService->match($this->workerEngineService->getCurrentVersion(), $event->type, $event->elementType, WorkerEngineService::MODE_DEFERRED, [], true)['hasCandidates'];
    }

    /**
     * Matches a message of the matching queue, which has no values: they are read from the stored element.
     *
     * @param array<string, mixed> $message
     *
     * @return list<string> the ids of the created jobs
     */
    public function matchMessage(array $message): array
    {
        $type = $message['event'] ?? null;
        $elementId = $message['elementId'] ?? null;
        $elementType = $message['elementType'] ?? null;
        if (!is_string($type) || !in_array($type, WorkerDefinition::EVENTS, true) || !is_string($elementId) || !is_string($elementType) || !Uuid::isValid($elementId)) {
            return [];
        }
        $document = [];
        if (WorkerDefinition::EVENT_POST_DELETE !== $type) {
            $element = $this->elementManager->getElement(Uuid::fromString($elementId));
            if (null === $element) {
                return []; // obsolete, the element is gone
            }
            $document = self::withoutInternalProperties($element->getProperties());
        }
        /** @var list<string> $changeNames */
        $changeNames = is_array($message['changes'] ?? null) ? array_values(array_filter($message['changes'], is_string(...))) : [];
        $changes = [];
        foreach ($changeNames as $name) {
            /** @psalm-suppress MixedAssignment */
            $changes[$name] = $document[$name] ?? null;
        }
        $file = $this->schemaRuleService->describeFile($document['file'] ?? null);
        $event = new WorkerLifecycleEvent($type, Uuid::fromString($elementId), $elementType, $document, [], $changes, $file);
        $userId = is_string($message['userId'] ?? null) ? $message['userId'] : null;

        return $this->matchEvent($event, WorkerEngineService::MODE_DEFERRED, $userId);
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    public static function withoutInternalProperties(array $properties): array
    {
        return array_filter($properties, static fn (string|int $name): bool => !str_starts_with($name, '_'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParameters(WorkerLifecycleEvent $event, ?string $userId): array
    {
        return [
            'operation' => $event->getOperation(),
            'elementType' => $event->elementType,
            'document' => [] === $event->document ? new stdClass() : $event->document,
            'previous' => [] === $event->previous ? new stdClass() : $event->previous,
            'changes' => [] === $event->changes ? new stdClass() : $event->changes,
            'user' => ['id' => $userId ?? $this->schemaRuleService->getUserId()],
            'file' => $event->file,
            'event' => ['type' => $event->type],
        ];
    }
}
