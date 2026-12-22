<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Helper\CypherHelper;
use App\Service\ElementManager;
use App\Service\GraphStructureService;
use App\Service\Schema\EmbeddedExpressionService;
use App\Service\Schema\SchemaRuleService;
use App\Type\Uuid;
use App\Type\Worker\WorkerDefinition;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use InvalidArgumentException;
use Laudis\Neo4j\Databags\Statement;
use stdClass;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Creates jobs for a worker on demand, the work of the CLI `worker:run`: one element, or all elements with a type of
 * the worker whose rule is satisfied.
 */
class WorkerRunService
{
    public const string EVENT_MANUAL = 'manual';
    public const int PAGE_SIZE = 500;

    public function __construct(
        private WorkerJobEnqueueService $workerJobEnqueueService,
        private WorkerQueueService $workerQueueService,
        private WorkerTypePatternService $workerTypePatternService,
        private ElementManager $elementManager,
        private GraphStructureService $graphStructureService,
        private EmbeddedExpressionService $embeddedExpressionService,
        private SchemaRuleService $schemaRuleService,
        private CypherEntityManager $cypherEntityManager,
        private WorkerService $workerService,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * @return bool whether a job was created, false if it was merged with a waiting one
     *
     * @throws InvalidArgumentException if the element does not exist or has a type which the worker does not handle
     */
    public function enqueueElement(WorkerDefinition $worker, Uuid $elementId, string $priority): bool
    {
        $element = $this->elementManager->getElement($elementId);
        if (null === $element) {
            throw new InvalidArgumentException(sprintf("The element '%s' does not exist.", $elementId->toString()));
        }
        $type = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
        if (null === $type || !$this->matchesTypes($worker, $type)) {
            throw new InvalidArgumentException(sprintf("The type '%s' of the element is not one of the types of the worker.", $type ?? ''));
        }

        return null !== $this->enqueue($worker, $elementId->toString(), $type, $element->getProperties(), $priority);
    }

    /**
     * Creates a job if the element matches the types and the rule of the worker, with the same merge check as
     * {@see enqueueElement()}.
     *
     * @return bool|null null if the worker does not match the element, true if a job was created, false if it was merged
     *                   with a waiting one
     */
    public function enqueueElementIfMatching(WorkerDefinition $worker, NodeElementInterface|RelationElementInterface $element, string $priority): ?bool
    {
        $id = $element->getId();
        $type = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
        if (null === $id || null === $type || !$this->matchesTypes($worker, $type) || !$this->satisfiesRule($worker, $type, $element->getProperties())) {
            return null;
        }

        return null !== $this->enqueue($worker, $id->toString(), $type, $element->getProperties(), $priority);
    }

    /**
     * Creates jobs for all elements with a matching type and a satisfied rule, page by page.
     *
     * @param callable(int, int): void|null $onPage  called after each page with the number of created and merged jobs of the page
     * @param callable(): void|null         $onPause called when the enqueueing waits for the queue to shrink
     *
     * @return array{created: int, merged: int, skipped: int}
     */
    public function enqueueAll(WorkerDefinition $worker, string $priority, ?callable $onPage = null, ?callable $onPause = null, int $pauseInSeconds = 5): array
    {
        $result = ['created' => 0, 'merged' => 0, 'skipped' => 0];
        $threshold = $this->emberNexusConfiguration->getWorkers()->enqueueAllPauseThreshold;
        foreach ([[true, $this->graphStructureService->getNodeTypes()], [false, $this->graphStructureService->getRelationTypes()]] as [$isNode, $types]) {
            foreach ($types as $type) {
                if (!$this->matchesTypes($worker, $type)) {
                    continue;
                }
                $cursor = '';
                $full = true;
                do {
                    $ids = $this->getPage($isNode, $type, $cursor);
                    if ([] === $ids) {
                        break;
                    }
                    $cursor = $ids[array_key_last($ids)];
                    if (null === $this->workerService->find($worker->id->toString())) {
                        return $result; // deleted in the meantime, its queues must not be created again
                    }
                    while ($this->workerQueueService->count(WorkerQueueService::getJobQueueName($worker->id->toString(), $priority)) > $threshold) {
                        null === $onPause || $onPause();
                        sleep($pauseInSeconds);
                    }
                    $page = $this->enqueuePage($worker, $type, $ids, $priority);
                    $result['created'] += $page['created'];
                    $result['merged'] += $page['merged'];
                    $result['skipped'] += $page['skipped'];
                    null === $onPage || $onPage($page['created'], $page['merged']);
                    $full = self::PAGE_SIZE === count($ids);
                } while ($full);
            }
        }

        return $result;
    }

    /**
     * @param list<string> $ids
     *
     * @return array{created: int, merged: int, skipped: int}
     */
    private function enqueuePage(WorkerDefinition $worker, string $type, array $ids, string $priority): array
    {
        $result = ['created' => 0, 'merged' => 0, 'skipped' => 0];
        $elements = $this->elementManager->getElements(array_map(Uuid::fromString(...), $ids));
        foreach ($elements as $element) {
            $id = $element->getId();
            if (null === $id) {
                continue;
            }
            if (!$this->satisfiesRule($worker, $type, $element->getProperties())) {
                ++$result['skipped'];
                continue;
            }
            null === $this->enqueue($worker, $id->toString(), $type, $element->getProperties(), $priority) ? ++$result['merged'] : ++$result['created'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function enqueue(WorkerDefinition $worker, string $elementId, string $type, array $properties, string $priority): ?string
    {
        return $this->workerJobEnqueueService->enqueueForWorker([
            'elementId' => $elementId,
            'elementType' => $type,
            'event' => self::EVENT_MANUAL,
            // the same as in rules: every property counts as changed
            'changes' => array_map(strval(...), array_keys(WorkerMatchingService::withoutInternalProperties($properties))),
        ], $worker->id->toString(), [], $priority);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function satisfiesRule(WorkerDefinition $worker, string $type, array $properties): bool
    {
        if (null === $worker->rule || '' === $worker->rule) {
            return true;
        }
        $document = WorkerMatchingService::withoutInternalProperties($properties);
        $results = $this->embeddedExpressionService->evaluate([$worker->rule], [
            'operation' => 'update',
            'elementType' => $type,
            'document' => [] === $document ? new stdClass() : $document,
            'previous' => new stdClass(),
            // nothing was written, rules which look at changes see every property as changed
            'changes' => [] === $document ? new stdClass() : $document,
            'user' => ['id' => $this->schemaRuleService->getUserId()],
            'file' => $this->schemaRuleService->describeFile($document['file'] ?? null),
            'event' => ['type' => self::EVENT_MANUAL],
        ]);

        return isset($results[0]) && !$results[0]->isFailure() && true === $results[0]->getValue();
    }

    private function matchesTypes(WorkerDefinition $worker, string $type): bool
    {
        foreach ($worker->types as $pattern) {
            if ($this->workerTypePatternService->matches($pattern, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getPage(bool $isNode, string $type, string $cursor): array
    {
        $escaped = CypherHelper::escapeIdentifier($type);
        $pattern = $isNode ? '(e:'.$escaped.')' : '()-[e:'.$escaped.']->()';
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH '.$pattern.' WHERE e.id > $cursor RETURN e.id AS id ORDER BY id LIMIT '.self::PAGE_SIZE,
            ['cursor' => $cursor]
        ));
        $ids = [];
        foreach ($result as $row) {
            $id = $row->get('id');
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
