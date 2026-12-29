<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementPreDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\CypherRowHelper;
use App\Service\AccessResultCacheService;
use App\Service\DescendantDeletionService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFileDeletionService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementManager;
use App\Service\ElementRequestLockService;
use App\Service\ElementTypeService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockParentService;
use App\Service\Lock\ElementLockService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\TypeWriteLockService;
use App\Service\UploadService;
use App\Type\AccessType;
use App\Type\Bulk\BulkLine;
use App\Type\Bulk\BulkRequest;
use App\Type\FragmentGroup;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Psr\EventDispatcher\EventDispatcherInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;
use Throwable;

/**
 * Applies the `DELETE` lines of a bulk request, with the checks and events of the single endpoint. All lines are checked
 * before anything is deleted, as whether an element loses its last owner depends on everything the request deletes.
 *
 * @phpstan-type Target array{line: BulkLine, id: string, type: string, isNode: bool, endId: string|null, internalId: string|null, childIds: list<string>}
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class BulkDeletionService
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementTypeService $elementTypeService,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockService $elementLockService,
        private ElementLockGuardService $elementLockGuardService,
        private ElementLockParentService $elementLockParentService,
        private ElementRequestLockService $elementRequestLockService,
        private BuiltInSchemaProvider $builtInSchemaProvider,
        private TypeWriteLockService $typeWriteLockService,
        private DescendantDeletionService $descendantDeletionService,
        private ElementFileDeletionService $elementFileDeletionService,
        private UploadService $uploadService,
        private ElementFragmentizeService $elementFragmentizeService,
        private BulkAccessPrimingService $bulkAccessPrimingService,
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
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    /**
     * @param list<BulkLine> $lines
     */
    public function delete(BulkRequest $request, array $lines): void
    {
        try {
            $targets = [];
            foreach (array_chunk($lines, BulkRequestService::CHUNK_SIZE) as $chunk) {
                $this->refreshLocks($request);
                $targets = [...$targets, ...$this->check($request, $chunk)];
            }
            // as late as possible, the locks of ancestors can be taken while the request runs. Not per chunk: whether
            // ownership may be removed depends on what else gets deleted
            $targets = $this->checkOwnership($request, $this->failLocked($targets));
            // relations first, so that none is gone already because its node was deleted
            usort($targets, static fn (array $a, array $b): int => $a['isNode'] <=> $b['isNode']);
            /** @var array<string, true> $scheduled orphans whose deletion is queued */
            $scheduled = [];
            foreach (array_chunk($targets, BulkRequestService::STORED_CHUNK_SIZE) as $chunk) {
                $this->deleteChunk($this->failUnlocked($request, $chunk), $scheduled);
            }
        } catch (Throwable $throwable) {
            foreach ($lines as $line) {
                if (!$line->isDone()) {
                    $this->bulkProblemService->failLine($line, $throwable, 'The element may have been deleted only partially.');
                }
            }
        } finally {
            $this->elementRequestLockService->releaseMany($request->requestLocks);
            $request->requestLocks = [];
            $this->accessResultCacheService->forget();
        }
    }

    /**
     * The locks are held while all deletions of the request are checked and executed, which can take long.
     */
    private function refreshLocks(BulkRequest $request): void
    {
        $request->requestLocks = $this->elementRequestLockService->refreshMany($request->requestLocks, BulkRequestService::REQUEST_LOCK_TTL_IN_MILLISECONDS);
    }

    /**
     * @param list<Target> $targets
     *
     * @return list<Target> the targets whose request lock is still held
     */
    private function failUnlocked(BulkRequest $request, array $targets): array
    {
        $this->refreshLocks($request);
        $locked = [];
        foreach ($targets as $target) {
            if (!isset($request->requestLocks[$target['id']])) {
                $this->bulkProblemService->failLine($target['line'], $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The lock of the element with id '%s' expired, please retry.", $target['id'])));
                continue;
            }
            $locked[] = $target;
        }

        return $locked;
    }

    /**
     * The checks which depend on the element alone.
     *
     * @param list<BulkLine> $lines
     *
     * @return list<Target>
     */
    private function check(BulkRequest $request, array $lines): array
    {
        $ids = array_map(static fn (BulkLine $line): Uuid => $line->id ?? Uuid::generate(), $lines);
        $unconditional = $this->bulkAccessPrimingService->primeNodes($request->userId, $ids, AccessType::DELETE);
        $relations = $this->bulkAccessPrimingService->primeRelations($request->userId, $ids, AccessType::DELETE);
        $accessible = [];
        foreach ($lines as $line) {
            try {
                /** @var Uuid $id */
                $id = $line->id;
                $this->elementAccessGuardService->assertHasAccessToElement($request->userId, $id, AccessType::DELETE);
                $accessible[] = $line;
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }

        // only for elements the user may delete, and before the element locks are checked: nobody can lock an element
        // while its request lock is held, see failLocked()
        $request->requestLocks += $this->elementRequestLockService->acquireMany(
            array_map(static fn (BulkLine $line): Uuid => $line->id ?? Uuid::generate(), $accessible),
            BulkRequestService::REQUEST_LOCK_TTL_IN_MILLISECONDS
        );

        $allowed = [];
        foreach ($accessible as $line) {
            try {
                /** @var Uuid $id */
                $id = $line->id;
                if (!isset($request->requestLocks[$id->toString()])) {
                    throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently modifying the element with id '%s', please retry once it has finished.", $id->toString()));
                }
                $resolved = $this->elementTypeService->resolve($id) ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
                if ($this->builtInSchemaProvider->isManagedType($resolved->getType())) {
                    throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("Elements of the type '%s' can't be deleted with the generic element endpoints.", $resolved->getType()));
                }
                $this->typeWriteLockService->assertNotLocked($resolved->getType());
                $allowed[] = [
                    'line' => $line,
                    'id' => $id->toString(),
                    'type' => $resolved->getType(),
                    'isNode' => $resolved->isNode(),
                    'endId' => $relations[$id->toString()]['endId'] ?? null,
                    'internalId' => $relations[$id->toString()]['internalId'] ?? null,
                    'childIds' => [],
                ];
            } catch (Throwable $throwable) {
                $this->bulkProblemService->failLine($line, $throwable);
            }
        }

        $childIds = $this->getChildIds($allowed);

        $targets = [];
        foreach ($allowed as $target) {
            $target['childIds'] = $childIds[$target['id']] ?? [];
            if ([] !== $target['childIds'] && !isset($unconditional[$target['id']])) {
                $this->bulkProblemService->failLine($target['line'], $this->client403ForbiddenExceptionFactory->createFromTemplate('Deleting an element which has children requires delete access to it without any condition.'));
                continue;
            }
            $targets[] = $target;
        }

        return $targets;
    }

    /**
     * @param list<Target> $targets
     *
     * @return list<Target> the targets which no lock forbids to delete
     */
    private function failLocked(array $targets): array
    {
        if (!$this->elementLockService->hasAnyLocks()) {
            return $targets;
        }
        $refusals = [];
        foreach (array_chunk($targets, BulkRequestService::CHUNK_SIZE) as $chunk) {
            $ids = array_map(static fn (array $target): Uuid => Uuid::fromString($target['id']), $chunk);
            $refusals += $this->elementLockGuardService->getRemovalRefusals($ids, $this->elementLockParentService->getFolderIdsMany($ids));
        }
        $allowed = [];
        foreach ($targets as $target) {
            if (isset($refusals[$target['id']])) {
                $this->bulkProblemService->failLine($target['line'], $refusals[$target['id']]);
                continue;
            }
            $allowed[] = $target;
        }

        return $allowed;
    }

    /**
     * @param list<Target> $targets
     *
     * @return array<string, list<string>> ids of the children of the nodes
     */
    private function getChildIds(array $targets): array
    {
        $idsByLabel = [];
        foreach ($targets as $target) {
            if ($target['isNode']) {
                $idsByLabel[$target['type']][] = $target['id'];
            }
        }
        $childIds = [];
        foreach ($idsByLabel as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf('UNWIND $ids AS id MATCH (:%s {id: id})-[:OWNS]->(child) RETURN DISTINCT id, child.id AS childId', CypherHelper::escapeIdentifier($label)),
                ['ids' => $ids]
            ));
            foreach ($result as $row) {
                $childIds[CypherRowHelper::requireString($row->get('id'))][] = CypherRowHelper::requireString($row->get('childId'));
            }
        }

        return $childIds;
    }

    /**
     * Refuses the lines which would take the last owner of an element away without the user being allowed to. A refused
     * line deletes nothing, which changes what the other lines leave behind, so this is repeated until nothing changes.
     *
     * @param list<Target> $targets
     *
     * @return list<Target>
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function checkOwnership(BulkRequest $request, array $targets): array
    {
        do {
            $deletedNodeIds = [];
            $deletedRelationIds = [];
            foreach ($targets as $target) {
                if ($target['isNode']) {
                    $deletedNodeIds[$target['id']] = true;
                } else {
                    $deletedRelationIds[$target['id']] = true;
                }
            }
            $ends = [];
            $candidates = [];
            foreach ($targets as $target) {
                if (null !== $target['endId'] && 'OWNS' === $target['type'] && !isset($deletedNodeIds[$target['endId']])) {
                    $ends[$target['endId']] = true;
                    $candidates[$target['endId']] = true;
                }
                if ($request->rejectOrphans) {
                    foreach ($target['childIds'] as $childId) {
                        if (!isset($deletedNodeIds[$childId])) {
                            $candidates[$childId] = true;
                        }
                    }
                }
            }
            $orphans = $this->getOrphans(array_map(strval(...), array_keys($candidates)), array_map(strval(...), array_keys($deletedNodeIds)), array_map(strval(...), array_keys($deletedRelationIds)));
            $orphanedEnds = array_map(static fn (string $id): Uuid => Uuid::fromString($id), array_values(array_filter(array_map(strval(...), array_keys($ends)), static fn (string $id): bool => isset($orphans[$id]))));
            // delete access to the start node is enough to delete the relation, and passes on to the end node; users
            // who may only hand out access to the end node must not delete it this way
            $deletableEnds = $this->bulkAccessPrimingService->primeNodes($request->userId, $orphanedEnds, AccessType::DELETE);

            $kept = [];
            foreach ($targets as $target) {
                $endId = 'OWNS' === $target['type'] && !$target['isNode'] ? $target['endId'] : null;
                if (null !== $endId && isset($orphans[$endId]) && !isset($deletableEnds[$endId])) {
                    $this->bulkProblemService->failLine($target['line'], $this->client403ForbiddenExceptionFactory->createFromTemplate('Removing the last ownership of an element requires delete access to it without any condition.'));
                    continue;
                }
                $orphaned = null !== $endId && isset($orphans[$endId]);
                foreach ($target['childIds'] as $childId) {
                    $orphaned = $orphaned || (!isset($deletedNodeIds[$childId]) && isset($orphans[$childId]));
                }
                if ($request->rejectOrphans && $orphaned) {
                    $this->bulkProblemService->failLine($target['line'], $this->client409ConflictExceptionFactory->createFromDetail('The deletion would leave elements without an owner, which the preference "orphans=reject" forbids.'));
                    continue;
                }
                // only the relation which takes the last owner away queues the deletion of the end node
                if (null !== $endId && !isset($orphans[$endId])) {
                    $target['endId'] = null;
                }
                $kept[] = $target;
            }
            $changed = count($kept) !== count($targets);
            $targets = $kept;
        } while ($changed);

        return $targets;
    }

    /**
     * @param list<string> $candidateIds
     * @param list<string> $deletedNodeIds
     * @param list<string> $deletedRelationIds
     *
     * @return array<string, true> the candidates which no user or group owns anymore, without what is deleted
     */
    private function getOrphans(array $candidateIds, array $deletedNodeIds, array $deletedRelationIds): array
    {
        $idsByLabel = [];
        foreach ($this->elementTypeService->resolveMany(array_map(Uuid::fromString(...), $candidateIds)) as $id => $resolved) {
            if (null !== $resolved && $resolved->isNode() && !in_array($resolved->getType(), DescendantDeletionService::KEPT_TYPES, true)) {
                $idsByLabel[$resolved->getType()][] = $id;
            }
        }
        $orphans = [];
        foreach ($idsByLabel as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf("UNWIND \$ids AS id MATCH (element:%s {id: id})\n", CypherHelper::escapeIdentifier($label)).
                "WHERE NOT EXISTS {\n".
                "  MATCH path=(owner)-[:OWNS*1..]->(element)\n".
                "  WHERE (owner:User OR owner:Group)\n".
                "    AND none(n IN nodes(path) WHERE n.id IN \$deletedNodeIds)\n".
                "    AND none(r IN relationships(path) WHERE r.id IN \$deletedRelationIds)\n".
                "}\n".
                'RETURN element.id AS id',
                ['ids' => $ids, 'deletedNodeIds' => $deletedNodeIds, 'deletedRelationIds' => $deletedRelationIds]
            ));
            foreach ($result as $row) {
                $orphans[CypherRowHelper::requireString($row->get('id'))] = true;
            }
        }

        return $orphans;
    }

    /**
     * @param list<Target>        $targets
     * @param array<string, true> $scheduled
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function deleteChunk(array $targets, array &$scheduled): void
    {
        [$bundles, $internalIds] = $this->loadBundles($targets);
        if ([] === $bundles) {
            return;
        }

        $elements = $this->getElementsOfBundles($bundles);
        $fileOperations = [];
        foreach ($elements as $id => $element) {
            $fileOperations[$id] = $this->elementFileDeletionService->getFileOperationsOfElements([$element]);
        }
        $etagKeys = $this->bulkElementEventService->getEtagKeysOfExistingElements(array_values($elements));
        $fragmentGroups = [];
        foreach ($elements as $id => $element) {
            $this->eventDispatcher->dispatch(new ElementPreDeleteEvent($element, true));
            $fragmentGroups[$id] = $this->elementFragmentizeService->fragmentize($element);
        }

        $result = $this->bulkChunkWriter->write($bundles, function (array $batch) use ($fragmentGroups, $internalIds): array {
            $relations = [];
            $nodes = [];
            foreach ($batch as $bundle) {
                foreach ($bundle['elements'] as $element) {
                    $id = (string) $element->getId()?->toString();
                    if ($element instanceof NodeElementInterface) {
                        $nodes[$id] = $fragmentGroups[$id];
                    } else {
                        $relations[$id] = ['id' => $id, 'internalId' => $internalIds[$id] ?? ''];
                    }
                }
            }

            return $this->bulkStatementFactory->deleteElements(array_values($relations), array_values($nodes));
        });
        foreach ($result['failures'] as $failure) {
            $this->bulkProblemService->failLine($failure['item']['target']['line'], $failure['exception'], 'The element could not be deleted.');
        }

        $deletedBundles = array_values(array_filter($bundles, static fn (array $bundle): bool => !$bundle['target']['line']->isDone()));
        $deleted = $this->getElementsOfBundles($deletedBundles);
        if ([] === $deleted) {
            return;
        }
        // neither the queueing of follow-up work may stop the cleanup of what is already gone
        $unqueued = $this->scheduleDescendantDeletion($deletedBundles, $scheduled);
        $deletedFragmentGroups = array_values(array_intersect_key($fragmentGroups, $deleted));
        $failed = $this->bulkDocumentStore->delete($deletedFragmentGroups);
        $failed += $this->bulkDocumentStore->deleteSearchDocuments(array_map(static fn (FragmentGroup $fragmentGroup) => $fragmentGroup->getElasticFragment(), $deletedFragmentGroups));
        $this->accessResultCacheService->forget();
        $this->bulkElementEventService->expire($etagKeys);
        foreach ($deleted as $id => $element) {
            try {
                $this->eventDispatcher->dispatch(new ElementPostDeleteEvent($element, true));
            } catch (Throwable $throwable) {
                $unqueued[$id] = $throwable;
            }
        }
        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();
        foreach ($deleted as $element) {
            $id = $element->getId();
            if (null !== $id) {
                $this->elementTypeService->forget($id);
            }
        }
        $this->eventDispatcher->dispatch(new ElementsFlushedEvent([], [], array_values($deleted), []));
        // only after the elements were deleted: if that fails, their content must stay untouched
        $this->elementFileDeletionService->deleteFiles(array_merge(...array_values(array_intersect_key($fileOperations, $deleted))));
        $this->deleteUploads(array_map(strval(...), array_keys($deleted)));

        foreach ($deletedBundles as $bundle) {
            foreach ($bundle['elements'] as $element) {
                $id = (string) $element->getId()?->toString();
                if (isset($unqueued[$id])) {
                    $this->bulkProblemService->failLine($bundle['target']['line'], $unqueued[$id], 'The element was deleted, but not all follow-up work could be queued.');
                    continue 2;
                }
                if (isset($failed[$id])) {
                    $this->bulkProblemService->failLine($bundle['target']['line'], $this->server500InternalServerErrorExceptionFactory->createFromTemplate('The element was deleted only partially.'));
                    continue 2;
                }
            }
            $bundle['target']['line']->succeed(204);
        }
    }

    /**
     * Queues the deletion of what may have lost its owner. Right after the graph write: once an element is gone, no
     * later request can queue it again.
     *
     * @param list<array{target: Target, elements: list<NodeElementInterface|RelationElementInterface>}> $deletedBundles
     * @param array<string, true>                                                                        $scheduled
     *
     * @return array<string, Throwable> by id of the elements whose descendants could not be queued
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    private function scheduleDescendantDeletion(array $deletedBundles, array &$scheduled): array
    {
        $failures = [];
        foreach ($deletedBundles as $bundle) {
            $target = $bundle['target'];
            $orphanCandidates = $target['childIds'];
            if ($target['isNode']) {
                // includes children which were added after the checks
                foreach ($bundle['elements'] as $element) {
                    if ($element instanceof RelationElementInterface && 'OWNS' === $element->getType() && $element->getStart()?->toString() === $target['id']) {
                        $orphanCandidates[] = (string) $element->getEnd()?->toString();
                    }
                }
                $orphanCandidates = array_values(array_unique($orphanCandidates));
            } else {
                $endId = $target['endId'];
                $orphanCandidates = 'OWNS' === $target['type'] && null !== $endId && !isset($scheduled[$endId]) ? [$endId] : [];
                foreach ($orphanCandidates as $candidate) {
                    $scheduled[$candidate] = true;
                }
            }
            try {
                $this->descendantDeletionService->scheduleDeletion(Uuid::fromString($target['id']), true, $orphanCandidates);
            } catch (Throwable $throwable) {
                $failures[$target['id']] = $throwable;
                // another relation to the same end node may still queue it
                if (!$target['isNode']) {
                    foreach ($orphanCandidates as $candidate) {
                        unset($scheduled[$candidate]);
                    }
                }
            }
        }

        return $failures;
    }

    /**
     * A node is deleted together with every relation touching it.
     *
     * @param list<Target> $targets
     *
     * @return array{list<array{target: Target, elements: list<NodeElementInterface|RelationElementInterface>}>, array<string, string>} the
     *                                                                                                                                  bundles and the
     *                                                                                                                                  internal ids of
     *                                                                                                                                  their relations
     */
    private function loadBundles(array $targets): array
    {
        $elements = [];
        foreach ($this->elementManager->getElements(array_map(static fn (array $target): Uuid => Uuid::fromString($target['id']), $targets)) as $element) {
            $elements[(string) $element->getId()?->toString()] = $element;
        }

        $idsByLabel = [];
        foreach ($targets as $target) {
            if ($target['isNode']) {
                $idsByLabel[$target['type']][] = $target['id'];
            }
        }
        $relationIds = [];
        $allRelationIds = [];
        $internalIds = [];
        foreach ($targets as $target) {
            if (null !== $target['internalId']) {
                $internalIds[$target['id']] = $target['internalId'];
            }
        }
        foreach ($idsByLabel as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf('UNWIND $ids AS id MATCH (:%s {id: id})-[relation]-() RETURN DISTINCT id, relation.id AS relationId, elementId(relation) AS internalId', CypherHelper::escapeIdentifier($label)),
                ['ids' => $ids]
            ));
            foreach ($result as $row) {
                $relationIds[CypherRowHelper::requireString($row->get('id'))][] = CypherRowHelper::requireString($row->get('relationId'));
                $allRelationIds[CypherRowHelper::requireString($row->get('relationId'))] = true;
                $internalIds[CypherRowHelper::requireString($row->get('relationId'))] = CypherRowHelper::requireString($row->get('internalId'));
            }
        }
        $relations = [];
        foreach ($this->elementManager->getElements(array_map(static fn (int|string $id): Uuid => Uuid::fromString($id), array_keys($allRelationIds))) as $relation) {
            $relations[(string) $relation->getId()?->toString()] = $relation;
        }

        $bundles = [];
        foreach ($targets as $target) {
            $element = $elements[$target['id']] ?? null;
            if (null === $element) {
                // deleted by a concurrent request
                $this->bulkProblemService->failLine($target['line'], $this->client404NotFoundExceptionFactory->createFromTemplate());
                continue;
            }
            $bundle = [$element];
            foreach ($relationIds[$target['id']] ?? [] as $relationId) {
                if (isset($relations[$relationId])) {
                    $bundle[] = $relations[$relationId];
                }
            }
            $bundles[] = ['target' => $target, 'elements' => $bundle];
        }

        return [$bundles, $internalIds];
    }

    /**
     * @param list<array{target: Target, elements: list<NodeElementInterface|RelationElementInterface>}> $bundles
     *
     * @return array<string, NodeElementInterface|RelationElementInterface> without duplicates, by id
     */
    private function getElementsOfBundles(array $bundles): array
    {
        $elements = [];
        foreach ($bundles as $bundle) {
            foreach ($bundle['elements'] as $element) {
                $elements[(string) $element->getId()?->toString()] = $element;
            }
        }

        return $elements;
    }

    /**
     * @param list<string> $elementIds
     */
    private function deleteUploads(array $elementIds): void
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (upload:Upload) WHERE upload.uploadTarget IN $ids RETURN DISTINCT upload.uploadTarget AS id',
            ['ids' => $elementIds]
        ));
        foreach ($result as $row) {
            $this->uploadService->deleteUploadsTargeting(Uuid::fromString(CypherRowHelper::requireString($row->get('id'))));
        }
        $this->elementManager->flush();
    }
}
