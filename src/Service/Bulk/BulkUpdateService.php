<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\EventSystem\EntityManager\Event\ElementPreMergeEvent;
use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Helper\CypherRowHelper;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\AccessResultCacheService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementManager;
use App\Service\ElementRequestLockService;
use App\Service\ElementTypeService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\ResetElementPropertiesService;
use App\Service\UpdateElementFromRawDataService;
use App\Type\AccessType;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkMethod;
use App\Type\Bulk\BulkRequest;
use App\Type\FragmentGroup;
use App\Type\Uuid;
use Psr\EventDispatcher\EventDispatcherInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;
use Throwable;

/**
 * Applies the `PUT` and `PATCH` lines of a bulk request, with the checks and events of the single endpoints.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class BulkUpdateService
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementTypeService $elementTypeService,
        private ElementAccessGuardService $elementAccessGuardService,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
        private ElementLockGuardService $elementLockGuardService,
        private ElementRequestLockService $elementRequestLockService,
        private ResetElementPropertiesService $resetElementPropertiesService,
        private UpdateElementFromRawDataService $updateElementFromRawDataService,
        private ElementFragmentizeService $elementFragmentizeService,
        private BulkAccessPrimingService $bulkAccessPrimingService,
        private BulkRequestParser $bulkRequestParser,
        private BulkStatementFactory $bulkStatementFactory,
        private BulkChunkWriter $bulkChunkWriter,
        private BulkDocumentStore $bulkDocumentStore,
        private BulkElementEventService $bulkElementEventService,
        private BulkProblemService $bulkProblemService,
        private EventDispatcherInterface $eventDispatcher,
        private AccessResultCacheService $accessResultCacheService,
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    /**
     * @param list<BulkLine> $lines
     */
    public function update(BulkRequest $request, array $lines): void
    {
        try {
            $this->updateLines($request, $lines);
        } catch (Throwable $throwable) {
            foreach ($lines as $line) {
                if (!$line->isDone()) {
                    $this->bulkProblemService->failLine($line, $throwable, 'The element may have been written only partially.');
                }
            }
        } finally {
            $this->elementRequestLockService->releaseMany($request->requestLocks);
            $request->requestLocks = [];
            $this->accessResultCacheService->forget();
        }
    }

    /**
     * @param list<BulkLine> $lines
     */
    private function updateLines(BulkRequest $request, array $lines): void
    {
        $lines = $this->lock($request, $this->checkAccess($request, $lines));

        $elements = [];
        foreach ($this->elementManager->getElements(array_map(static fn (BulkLine $line): Uuid => $line->id ?? Uuid::generate(), $lines)) as $element) {
            $elements[(string) $element->getId()?->toString()] = $element;
        }

        $items = [];
        foreach ($lines as $line) {
            try {
                $element = $elements[(string) $line->id?->toString()] ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
                $items[] = ['line' => $line, 'element' => $this->applyLine($request, $line, $element)];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }
        $this->write($items);
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return list<BulkLine> the lines whose elements the user may change
     */
    private function checkAccess(BulkRequest $request, array $lines): array
    {
        $ids = array_map(static fn (BulkLine $line): Uuid => $line->id ?? Uuid::generate(), $lines);
        $this->bulkAccessPrimingService->primeNodes($request->userId, $ids, AccessType::UPDATE);
        $this->bulkAccessPrimingService->primeRelations($request->userId, $ids, AccessType::UPDATE);

        $allowed = [];
        foreach ($lines as $line) {
            try {
                /** @var Uuid $id */
                $id = $line->id;
                $this->elementAccessGuardService->assertHasAccessToElement($request->userId, $id, AccessType::UPDATE);
                $allowed[] = $line;
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }

        return $allowed;
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return list<BulkLine> the lines whose elements no other request is changing
     */
    private function lock(BulkRequest $request, array $lines): array
    {
        $request->requestLocks = $this->elementRequestLockService->acquireMany(
            array_map(static fn (BulkLine $line): Uuid => $line->id ?? Uuid::generate(), $lines),
            BulkRequestService::REQUEST_LOCK_TTL_IN_MILLISECONDS
        );
        $locked = [];
        foreach ($lines as $line) {
            $id = (string) $line->id?->toString();
            if (isset($request->requestLocks[$id])) {
                $locked[] = $line;
                continue;
            }
            $this->bulkProblemService->failLine($line, $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently modifying the element with id '%s', please retry once it has finished.", $id)));
        }

        return $locked;
    }

    private function applyLine(BulkRequest $request, BulkLine $line, NodeElementInterface|RelationElementInterface $element): NodeElementInterface|RelationElementInterface
    {
        if ($element instanceof RelationElementInterface) {
            $this->accessGrantingRelationGuardService->assertMayModify($request->userId, $element);
        }
        $data = $this->bulkRequestParser->getData($request->body, $line);
        if (BulkMethod::PUT !== $line->method) {
            return $this->updateElementFromRawDataService->updateElementFromRawData($element, $data);
        }
        // rules have to see the stored state as `previous`, not the reset one
        $previousProperties = $element->getProperties();
        $element = $this->resetElementPropertiesService->resetElementProperties($element);

        return $this->updateElementFromRawDataService->updateElementFromRawData($element, $data, $previousProperties);
    }

    /**
     * @param list<array{line: BulkLine, element: NodeElementInterface|RelationElementInterface}> $items
     */
    private function write(array $items): void
    {
        $prepared = [];
        foreach ($items as $item) {
            try {
                $this->eventDispatcher->dispatch(new ElementPreMergeEvent($item['element']));
                $prepared[] = [...$item, 'fragments' => $this->elementFragmentizeService->fragmentize($item['element'])];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($item['line'], $throwable);
            }
        }
        $this->prepareMerge($prepared);
        // as late as possible: the locks of ancestors can be taken while the request runs
        $prepared = $this->failLocked($prepared);

        $result = $this->bulkChunkWriter->write($prepared, fn (array $batch): array => $this->bulkStatementFactory->updateElements(array_map(
            static fn (array $item): FragmentGroup => $item['fragments'],
            $batch
        )));
        foreach ($result['failures'] as $failure) {
            $this->bulkProblemService->failLine($failure['item']['line'], $failure['exception'], 'The element could not be written.');
        }

        $written = [];
        foreach ($prepared as $item) {
            if ($item['line']->isDone()) {
                continue;
            }
            if (!isset($result['written'][(string) $item['line']->id?->toString()])) {
                // deleted by a concurrent request
                $this->bulkProblemService->failLine($item['line'], $this->client404NotFoundExceptionFactory->createFromTemplate());
                continue;
            }
            $written[] = $item;
        }
        $this->finish($written);
    }

    /**
     * Only called while the request locks of the elements are held, so nobody can lock them from now on.
     *
     * @param list<array{line: BulkLine, element: NodeElementInterface|RelationElementInterface, fragments: FragmentGroup}> $prepared
     *
     * @return list<array{line: BulkLine, element: NodeElementInterface|RelationElementInterface, fragments: FragmentGroup}> the items which no lock forbids
     */
    private function failLocked(array $prepared): array
    {
        $ids = [];
        foreach ($prepared as $item) {
            $id = $item['line']->id;
            if (null !== $id && in_array($this->elementTypeService->resolveNodeLabel($id), ['File', 'Folder'], true)) {
                $ids[] = $id;
            }
        }
        $refusals = $this->elementLockGuardService->getLockedRefusals($ids);
        $allowed = [];
        foreach ($prepared as $item) {
            $refusal = $refusals[(string) $item['line']->id?->toString()] ?? null;
            if (null !== $refusal) {
                $this->bulkProblemService->failLine($item['line'], $refusal);
                continue;
            }
            $allowed[] = $item;
        }

        return $allowed;
    }

    /**
     * Reads the stored documents with one query per type, to move properties between the stores correctly.
     *
     * @param list<array{line: BulkLine, element: NodeElementInterface|RelationElementInterface, fragments: FragmentGroup}> $prepared
     */
    private function prepareMerge(array $prepared): void
    {
        $idsByCollection = [];
        foreach ($prepared as $item) {
            $fragment = $item['fragments']->getMongoFragment();
            $idsByCollection[CypherRowHelper::requireString($fragment->getCollection())][] = CypherRowHelper::requireString($fragment->getIdentifier());
        }
        $documents = [];
        foreach ($idsByCollection as $collection => $ids) {
            $documents += $this->elementManager->getMongoDocuments($collection, $ids);
        }
        foreach ($prepared as $item) {
            $this->elementManager->prepareMergeFragments($item['element'], $item['fragments'], $documents[(string) $item['line']->id?->toString()] ?? null);
        }
    }

    /**
     * @param list<array{line: BulkLine, element: NodeElementInterface|RelationElementInterface, fragments: FragmentGroup}> $written
     */
    private function finish(array $written): void
    {
        if ([] === $written) {
            return;
        }
        $fragmentGroups = array_map(static fn (array $item): FragmentGroup => $item['fragments'], $written);
        $elements = array_map(static fn (array $item): NodeElementInterface|RelationElementInterface => $item['element'], $written);

        $failed = $this->bulkDocumentStore->merge($fragmentGroups);
        $failed += $this->bulkDocumentStore->mergeSearchDocuments(array_map(static fn (FragmentGroup $fragmentGroup) => $fragmentGroup->getElasticFragment(), $fragmentGroups));
        $this->accessResultCacheService->forget();
        $this->bulkElementEventService->expire($this->bulkElementEventService->getEtagKeysOfExistingElements($elements));
        foreach ($elements as $element) {
            $this->eventDispatcher->dispatch(new ElementPostMergeEvent($element, true));
        }
        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();
        // a file can't be changed by writing properties
        $this->eventDispatcher->dispatch(new ElementsFlushedEvent([], $elements, [], []));

        foreach ($written as $item) {
            if (isset($failed[(string) $item['line']->id?->toString()])) {
                $this->bulkProblemService->failLine($item['line'], $this->server500InternalServerErrorExceptionFactory->createFromTemplate('The element was written only partially.'));
                continue;
            }
            $item['line']->succeed(204);
        }
    }
}
