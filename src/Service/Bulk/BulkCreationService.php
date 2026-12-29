<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPreCreateEvent;
use App\EventSystem\EntityManager\Event\ElementsCreatedEvent;
use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\AccessResultCacheService;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementTypeService;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use App\Service\GraphStructureService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Mphf\ElementTypeOverlayService;
use App\Service\PendingSearchDocumentService;
use App\Service\RelationCreationGuardService;
use App\Type\AccessType;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkRequest;
use App\Type\ElementKind;
use App\Type\FragmentGroup;
use App\Type\RelationElement;
use App\Type\ResolvedType;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;
use Throwable;

/**
 * Creates the nodes and relations of the `POST` lines of a bulk request, with the events of single creations.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class BulkCreationService
{
    public function __construct(
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private RelationCreationGuardService $relationCreationGuardService,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockGuardService $elementLockGuardService,
        private BulkAccessPrimingService $bulkAccessPrimingService,
        private BulkRequestParser $bulkRequestParser,
        private BulkStatementFactory $bulkStatementFactory,
        private BulkChunkWriter $bulkChunkWriter,
        private BulkDocumentStore $bulkDocumentStore,
        private BulkElementEventService $bulkElementEventService,
        private BulkProblemService $bulkProblemService,
        private EventDispatcherInterface $eventDispatcher,
        private ElementFragmentizeService $elementFragmentizeService,
        private ElementTypeService $elementTypeService,
        private ElementTypeOverlayService $elementTypeOverlayService,
        private GraphStructureService $graphStructureService,
        private PendingSearchDocumentService $pendingSearchDocumentService,
        private AccessResultCacheService $accessResultCacheService,
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private UrlGeneratorInterface $router,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    /**
     * @param list<BulkLine> $lines `POST` lines without start and end
     */
    public function createNodes(BulkRequest $request, array $lines): void
    {
        try {
            $this->writeNodes($request, $lines);
        } catch (Throwable $throwable) {
            $this->failUnwritten($lines, $throwable);
        } finally {
            $this->cleanUp();
        }
        foreach ($lines as $line) {
            if ($line->isFailed() && null !== $line->id) {
                $request->failedNodeIds[$line->id->toString()] = true;
            }
        }
    }

    /**
     * @param list<BulkLine> $lines `POST` lines with start or end
     */
    public function createRelations(BulkRequest $request, array $lines): void
    {
        try {
            $this->writeRelations($request, $lines);
        } catch (Throwable $throwable) {
            $this->failUnwritten($lines, $throwable);
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * @param list<BulkLine> $lines
     */
    private function writeRelations(BulkRequest $request, array $lines): void
    {
        // only nodes can be granted access to here, and the graph just returned them
        $this->elementTypeService->assumeExisting($this->primeAccess($request->userId, $lines));
        $items = [];
        foreach ($lines as $line) {
            try {
                /** @var Uuid $id */
                $id = $line->id;
                $type = (string) $line->type;
                $this->relationCreationGuardService->assertMayCreate($request->userId, $type, $line->startId, $line->endId, false);
                $relation = $this->createElementFromRawDataService->createElementFromRawData($id, $type, $line->startId, $line->endId, $this->bulkRequestParser->getData($request->body, $line));
                if (null !== $line->externalId) {
                    ExternalIdPropertyHelper::set($relation, $line->externalId);
                }
                $items[] = ['line' => $line, 'elements' => [$relation]];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }
        // if one is deleted from now on, the statement which writes its relation does not find it
        $this->elementTypeService->assumeExisting([]);

        $this->write(
            $items,
            fn (array $batch): array => $this->bulkStatementFactory->createRelations(array_map(
                static fn (array $item): FragmentGroup => $item['fragments'][0],
                $batch
            )),
            fn () => $this->failOwnershipOfLockedFolders($items)
        );
    }

    /**
     * @param list<BulkLine> $lines
     */
    private function writeNodes(BulkRequest $request, array $lines): void
    {
        $items = [];
        // the same for every line, and the lock check can walk all ancestors of the parent
        $refusal = null === $request->parentId ? null : $this->getRefusalToCreateIn($request->userId, $request->parentId);
        foreach ($lines as $line) {
            try {
                if (null !== $refusal) {
                    throw $refusal;
                }
                /** @var Uuid $id */
                $id = $line->id;
                $node = $this->createElementFromRawDataService->createElementFromRawData($id, (string) $line->type, rawData: $this->bulkRequestParser->getData($request->body, $line));
                if (null !== $line->externalId) {
                    ExternalIdPropertyHelper::set($node, $line->externalId);
                }
                // nodes with an external id belong to their collection, whichever endpoint creates them
                $owns = (new RelationElement())
                    ->setId(Uuid::generate())
                    ->setType('OWNS')
                    ->setStart($line->externalId->collection ?? $request->parentId ?? $request->userId)
                    ->setEnd($id);
                $items[] = ['line' => $line, 'elements' => [$node, $owns]];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }

        $this->write(
            $items,
            fn (array $batch): array => $this->createOwnedNodeStatements($batch),
            fn () => $this->failIfParentLocked($request->parentId, $items)
        );
    }

    /**
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>, fragments: list<FragmentGroup>}> $batch
     *
     * @return list<Statement>
     */
    private function createOwnedNodeStatements(array $batch): array
    {
        $byOwner = [];
        foreach ($batch as $item) {
            /** @var RelationElementInterface $owns */
            $owns = $item['elements'][1];
            $byOwner[(string) $owns->getStart()?->toString()][] = ['node' => $item['fragments'][0], 'owns' => $item['fragments'][1]];
        }
        $statements = [];
        foreach ($byOwner as $ownerId => $nodes) {
            $statements = [...$statements, ...$this->bulkStatementFactory->createOwnedNodes(Uuid::fromString((string) $ownerId), $nodes)];
        }

        return $statements;
    }

    /**
     * Writing handles its own errors, so whatever ends up here happened before anything was written.
     *
     * @param list<BulkLine> $lines
     */
    private function failUnwritten(array $lines, Throwable $throwable): void
    {
        foreach ($lines as $line) {
            if (!$line->isDone()) {
                $this->bulkProblemService->failLine($line, $throwable, 'The element was not written.');
            }
        }
    }

    private function cleanUp(): void
    {
        $this->elementTypeService->assumeExisting([]);
        $this->pendingSearchDocumentService->reset();
        $this->accessResultCacheService->forget();
    }

    /**
     * @param list<BulkLine> $lines
     *
     * @return array<string, true> ids of the start and end nodes to which the user holds the access without condition
     */
    private function primeAccess(Uuid $userId, array $lines): array
    {
        $startIds = [];
        $endIds = [];
        foreach ($lines as $line) {
            if (null !== $line->startId) {
                $startIds[$this->accessGrantingRelationGuardService->getRequiredAccessTypeOnStartNode((string) $line->type)->value][] = $line->startId;
            }
            if (null !== $line->endId) {
                $endIds[] = $line->endId;
            }
        }
        $granted = [];
        foreach ($startIds as $accessType => $ids) {
            $granted += $this->bulkAccessPrimingService->primeNodes($userId, $ids, AccessType::from($accessType));
        }

        return $granted + $this->bulkAccessPrimingService->primeNodes($userId, $endIds, AccessType::READ);
    }

    private function getRefusalToCreateIn(Uuid $userId, Uuid $parentId): ?Throwable
    {
        try {
            $this->assertMayCreateIn($userId, $parentId);
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    private function assertMayCreateIn(Uuid $userId, Uuid $parentId): void
    {
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::CREATE);
    }

    /**
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>}> $items
     */
    private function failIfParentLocked(?Uuid $parentId, array $items): void
    {
        if (null === $parentId || !in_array($this->elementTypeService->resolveNodeLabel($parentId), ['File', 'Folder'], true)) {
            return;
        }
        $refusal = $this->elementLockGuardService->getLockedRefusals([$parentId])[$parentId->toString()] ?? null;
        if (null === $refusal) {
            return;
        }
        foreach ($items as $item) {
            if (!$item['line']->isDone()) {
                $this->bulkProblemService->failLine($item['line'], $refusal);
            }
        }
    }

    /**
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>}> $items
     */
    private function failOwnershipOfLockedFolders(array $items): void
    {
        $folderIds = [];
        foreach ($items as $item) {
            $folderId = $this->relationCreationGuardService->getFolderToCheck((string) $item['line']->type, $item['line']->startId);
            if (null !== $folderId) {
                $folderIds[$folderId->toString()] = $folderId;
            }
        }
        $refusals = $this->elementLockGuardService->getLockedRefusals(array_values($folderIds));
        foreach ($items as $item) {
            $refusal = 'OWNS' === $item['line']->type ? $refusals[(string) $item['line']->startId?->toString()] ?? null : null;
            if (null !== $refusal && !$item['line']->isDone()) {
                $this->bulkProblemService->failLine($item['line'], $refusal);
            }
        }
    }

    /**
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>}>                                                            $items
     * @param callable(list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>, fragments: list<FragmentGroup>}>): list<Statement> $statements
     * @param callable(): void                                                                                                                                      $failLocked fails the lines which a lock forbids
     */
    private function write(array $items, callable $statements, callable $failLocked): void
    {
        $prepared = $this->prepare($items);
        try {
            // as late as possible: the locks of ancestors can be taken while the request runs
            $failLocked();
            $prepared = array_values(array_filter($prepared, static fn (array $item): bool => !$item['line']->isDone()));
            $result = $this->bulkChunkWriter->write($prepared, $statements);
            foreach ($result['failures'] as $failure) {
                $this->bulkProblemService->failLine($failure['item']['line'], $failure['exception'], 'The element could not be written.');
            }
            $this->finish($prepared, $result['written']);
        } catch (Throwable $throwable) {
            foreach ($prepared as $item) {
                if (!$item['line']->isDone()) {
                    $this->bulkProblemService->failLine($item['line'], $throwable, 'The element may have been written only partially.');
                }
            }
        }
    }

    /**
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>}> $items
     *
     * @return list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>, fragments: list<FragmentGroup>}>
     */
    private function prepare(array $items): array
    {
        $types = [];
        foreach ($items as $item) {
            foreach ($item['elements'] as $element) {
                $this->eventDispatcher->dispatch(new ElementPreCreateEvent($element));
                $isNode = $element instanceof NodeElementInterface;
                $type = (string) ($element instanceof NodeElementInterface ? $element->getLabel() : $element->getType());
                $id = (string) $element->getId()?->toString();
                $types[$id] = (new ResolvedType($isNode ? ElementKind::NODE : ElementKind::RELATION, $type))->encode();
                $this->graphStructureService->noteType($isNode, $type);
            }
        }
        // before the database write: from then on the elements are resolvable
        $this->elementTypeOverlayService->registerMany($types);
        foreach (array_keys($types) as $id) {
            $this->elementTypeService->forget(Uuid::fromString($id));
        }

        $prepared = [];
        foreach ($items as $item) {
            try {
                $fragments = [];
                foreach ($item['elements'] as $element) {
                    $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
                    $fragments[] = $fragmentGroup;
                    $this->pendingSearchDocumentService->hold((string) $element->getId()?->toString(), $fragmentGroup->getElasticFragment());
                }
                $prepared[] = [...$item, 'fragments' => $fragments];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($item['line'], $throwable);
            }
        }

        return $prepared;
    }

    /**
     * Everything which happens after the graph was written.
     *
     * @param list<array{line: BulkLine, elements: list<NodeElementInterface|RelationElementInterface>, fragments: list<FragmentGroup>}> $prepared
     * @param array<string, string>                                                                                                      $written  internal ids by id
     */
    private function finish(array $prepared, array $written): void
    {
        $elements = [];
        $fragmentGroups = [];
        foreach ($prepared as $item) {
            if ($item['line']->isDone()) {
                continue;
            }
            /** @var Uuid $id */
            $id = $item['line']->id;
            if (!isset($written[$id->toString()])) {
                // a node which the element needs was deleted by a concurrent request
                $this->bulkProblemService->failLine($item['line'], $this->client404NotFoundExceptionFactory->createFromTemplate());
                continue;
            }
            $elements = [...$elements, ...$item['elements']];
            $fragmentGroups = [...$fragmentGroups, ...$item['fragments']];
        }
        if ([] === $elements) {
            return;
        }

        $failed = $this->bulkDocumentStore->insert($fragmentGroups);
        $this->graphStructureService->applyPendingInvalidation();

        $nodeIds = [];
        $relationIds = [];
        $createdTypes = [];
        foreach ($elements as $element) {
            if ($element instanceof NodeElementInterface) {
                $nodeIds[] = (string) $element->getId()?->toString();
                $createdTypes[(string) $element->getLabel()] ??= ElementKind::NODE;
            } else {
                $relationIds[] = (string) $element->getId()?->toString();
                $createdTypes[(string) $element->getType()] ??= ElementKind::RELATION;
            }
        }
        $this->accessResultCacheService->forget();
        $this->bulkElementEventService->addSearchAccess($written, $nodeIds, $relationIds);
        $this->bulkElementEventService->expireEtagsOfCreatedElements($elements);
        foreach ($elements as $element) {
            $this->eventDispatcher->dispatch(new ElementPostCreateEvent($element, true));
        }
        $searchDocuments = array_intersect_key($this->pendingSearchDocumentService->releaseAll(), array_flip([...$nodeIds, ...$relationIds]));
        $failed += $this->bulkDocumentStore->createSearchDocuments(array_values($searchDocuments));
        // listeners of the post create events may have queued changes of their own
        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();

        foreach ($elements as $element) {
            $id = $element->getId();
            if (null !== $id) {
                $this->elementTypeService->forget($id);
            }
        }
        $this->eventDispatcher->dispatch(new ElementsCreatedEvent($createdTypes));
        $this->eventDispatcher->dispatch(new ElementsFlushedEvent($elements, [], [], []));

        foreach ($prepared as $item) {
            if ($item['line']->isDone()) {
                continue;
            }
            foreach ($item['elements'] as $element) {
                if (isset($failed[(string) $element->getId()?->toString()])) {
                    $this->bulkProblemService->failLine($item['line'], $this->server500InternalServerErrorExceptionFactory->createFromTemplate('The element was written only partially.'));
                    continue 2;
                }
            }
            $item['line']->succeed(201, $this->router->generate('get-element', ['id' => (string) $item['line']->id?->toString()]));
        }
    }
}
