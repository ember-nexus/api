<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Service\Schema\SchemaRuleService;
use App\Service\Worker\WorkerChangeCollector;
use App\Service\Worker\WorkerEventEmitterService;
use App\Service\Worker\WorkerMatchingService;
use App\Type\Worker\WorkerDefinition;
use App\Type\Worker\WorkerLifecycleEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Turns the writes of a flush into lifecycle events of workers, `postCreate`, `postUpdate` and `postDelete`. Writes
 * which only touch internal properties (`_` prefix, e.g. renditions) and writes without validated request (backup
 * loading, migrations, `user:create`, ...) emit nothing.
 */
class WorkerLifecycleEntityManagerEventListener
{
    public function __construct(
        private WorkerChangeCollector $workerChangeCollector,
        private WorkerEventEmitterService $workerEventEmitterService,
        private SchemaRuleService $schemaRuleService,
    ) {
    }

    #[AsEventListener]
    public function onElementsFlushedEvent(ElementsFlushedEvent $event): void
    {
        foreach ($event->getCreated() as $element) {
            $entry = $this->take($element);
            if (null === $entry) {
                continue;
            }
            $this->emit(WorkerDefinition::EVENT_POST_CREATE, $element, $entry['changes'], [], $event->hasFileChanged($element));
        }
        foreach ($event->getMerged() as $element) {
            $entry = $this->take($element);
            $changes = WorkerMatchingService::withoutInternalProperties($entry['changes'] ?? []);
            if ($event->hasFileChanged($element) && !array_key_exists('file', $changes)) {
                /** @psalm-suppress MixedAssignment */
                $changes['file'] = $element->getProperties()['file'] ?? null;
            }
            if ([] === $changes) {
                continue;
            }
            $this->emit(WorkerDefinition::EVENT_POST_UPDATE, $element, $changes, $entry['previous'] ?? [], false);
        }
        foreach ($event->getDeleted() as $element) {
            $this->emit(WorkerDefinition::EVENT_POST_DELETE, $element, [], $element->getProperties(), false);
        }
    }

    /**
     * @return array{changes: array<string, mixed>, previous: array<string, mixed>|null}|null
     */
    private function take(NodeElementInterface|RelationElementInterface $element): ?array
    {
        $id = $element->getId();

        return null === $id ? null : $this->workerChangeCollector->take($id);
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $previous
     */
    private function emit(string $type, NodeElementInterface|RelationElementInterface $element, array $changes, array $previous, bool $fileChanged): void
    {
        $id = $element->getId();
        $elementType = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
        if (null === $id || null === $elementType) {
            return;
        }
        $document = WorkerMatchingService::withoutInternalProperties($element->getProperties());
        $changes = WorkerMatchingService::withoutInternalProperties($changes);
        if ($fileChanged && !array_key_exists('file', $changes)) {
            /** @psalm-suppress MixedAssignment */
            $changes['file'] = $document['file'] ?? null;
        }
        $this->workerEventEmitterService->emit(new WorkerLifecycleEvent(
            $type,
            $id,
            $elementType,
            WorkerDefinition::EVENT_POST_DELETE === $type ? [] : $document,
            WorkerMatchingService::withoutInternalProperties($previous),
            $changes,
            $this->schemaRuleService->describeFile($document['file'] ?? null),
        ));
    }
}
