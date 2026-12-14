<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Helper\CypherHelper;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\Schema\TypeWriteLockService;
use App\Type\AccessType;
use App\Type\RabbitMQQueueType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;
use App\Type\WebDav\WebDavNodeKind;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use InvalidArgumentException;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Deletes what loses its owner through a deletion, used by `DELETE /<uuid>` and `DELETE` of WebDAV. The addressed
 * element is deleted immediately by the caller; the content below it, or the end node of a deleted `OWNS` relation,
 * asynchronously by `cron:delete-descendants`.
 *
 * An element stays only if a user or group still owns it, directly or through other elements. Below an implicit WebDAV
 * folder, which stays itself, the recursion follows the WebDAV tree and the setting `webdav.implicitElements`.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class DescendantDeletionService
{
    /**
     * Types which are managed by the API itself and never deleted because they have no owner.
     */
    private const array KEPT_TYPES = [...CreateElementFromRawDataService::RESERVED_TYPES, 'Group'];

    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private ElementTypeService $elementTypeService,
        private ElementFileDeletionService $elementFileDeletionService,
        private ElementFileRemovalService $elementFileRemovalService,
        private DeletionService $deletionService,
        private UploadService $uploadService,
        private TypeWriteLockService $typeWriteLockService,
        private WebDavTreeRepositoryInterface $repository,
        private AccessChecker $accessChecker,
        private AuthProvider $authProvider,
        private QueueService $queueService,
        private CypherEntityManager $cypherEntityManager,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    /**
     * Has to be checked before an element which has children is deleted, or the last ownership of one. Ownership passes unconditional access on to
     * everything which is owned, so this covers the whole content. Access which depends on a condition may only cover
     * parts of it.
     */
    public function assertContentCanBeDeleted(Uuid $elementId, string $detail = 'Deleting an element which has children requires delete access to it without any condition.'): void
    {
        if (!$this->accessChecker->hasUnconditionalAccessToNode($this->authProvider->getUserId(), $elementId, AccessType::DELETE)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate($detail);
        }
    }

    /**
     * Whether nobody owns the element anymore once the relation is deleted, so that the element has to be deleted too.
     * Elements which the API manages itself are kept in any case.
     */
    public function isLastOwnership(Uuid $relationId, Uuid $elementId): bool
    {
        $label = $this->elementTypeService->resolveNodeLabel($elementId);
        if (null === $label || in_array($label, self::KEPT_TYPES, true)) {
            return false;
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf("MATCH path=(o)-[:OWNS*1..]->(c:%s {id: \$id})\n", CypherHelper::escapeIdentifier($label)).
            "WHERE (o:User OR o:Group) AND none(r IN relationships(path) WHERE r.id = \$relationId)\n".
            'RETURN o.id LIMIT 1',
            ['id' => $elementId->toString(), 'relationId' => $relationId->toString()]
        ));

        return 0 === $result->count();
    }

    /**
     * Whether any of the children would be deleted together with their parent, i.e. nobody else owns it.
     *
     * @param list<string> $childIds
     */
    public function wouldAnyLoseItsOwner(Uuid $parentId, array $childIds): bool
    {
        foreach ($childIds as $childId) {
            $label = $this->elementTypeService->resolveNodeLabel(Uuid::fromString($childId));
            if (null !== $label && !in_array($label, self::KEPT_TYPES, true) && !$this->isOwned($childId, $label, [$parentId->toString() => true])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Queues the content of an element for deletion; to be called after the element itself was handled.
     *
     * @param bool         $parentDeleted false for implicit WebDAV folders, which stay
     * @param list<string> $childIds      children of the element which are looked at
     */
    public function scheduleDeletion(Uuid $parentId, bool $parentDeleted, array $childIds): void
    {
        if ([] === $childIds) {
            return;
        }
        $this->queueService->publishEvent(RabbitMQQueueType::RECURSIVE_DELETION_QUEUE, [
            'userId' => $this->authProvider->getUserId()->toString(),
            'parentId' => $parentId->toString(),
            'parentDeleted' => $parentDeleted,
            'childIds' => $childIds,
        ]);
    }

    /**
     * Deletes one element with its file, uploads and relations. Its children are not touched, see
     * {@see DescendantDeletionService::scheduleDeletion()}.
     */
    public function deleteElement(NodeElementInterface|RelationElementInterface $element): void
    {
        $elementId = $this->elementService->getElementId($element);
        $this->typeWriteLockService->assertNotLocked($this->elementTypeService->resolveNodeLabel($elementId) ?? '');
        $fileOperations = $this->elementFileDeletionService->getFileOperationsForDeletionOfElement($element);
        $this->uploadService->deleteUploadsTargeting($elementId);
        $this->elementManager->flush();
        $this->deletionService->delete($element);
        $this->elementFileDeletionService->deleteFiles($fileOperations);
    }

    /**
     * Handles one queued message. Leaves are deleted first, so that everything which is left stays reachable from the
     * ids of the message: a message which failed half way can simply be handled again.
     *
     * @param array<string, mixed> $message
     *
     * @return int number of changed elements
     */
    public function deleteDescendants(array $message): int
    {
        $userId = $message['userId'] ?? null;
        $parentId = $message['parentId'] ?? null;
        $childIds = $message['childIds'] ?? null;
        $parentDeleted = $message['parentDeleted'] ?? null;
        if (!is_string($userId) || !is_string($parentId) || !is_array($childIds) || !is_bool($parentDeleted)) {
            throw new InvalidArgumentException("Expected queue message to contain 'userId', 'parentId', 'parentDeleted' and 'childIds'.");
        }
        // changes are attributed to the user whose request deletes the content
        $this->authProvider->setUserAndToken(Uuid::fromString($userId));

        $actions = $this->collectActions($parentId, $parentDeleted, array_values(array_filter($childIds, is_string(...))));
        foreach (array_reverse($actions, true) as $id => $isImplicit) {
            $elementId = Uuid::fromString($id);
            $element = $this->elementManager->getElement($elementId);
            if (null === $element) {
                continue;
            }
            if (!$isImplicit) {
                $this->deleteElement($element);
                continue;
            }
            $this->typeWriteLockService->assertNotLocked($this->elementTypeService->resolveNodeLabel($elementId) ?? '');
            $this->elementFileRemovalService->removeFile($element);
        }

        return count($actions);
    }

    /**
     * Breadth first walk through the content of a collection, without changing anything.
     *
     * @param list<string> $childIds
     *
     * @return array<string, bool> ids of the elements to change, parents before children; true: only remove the binary
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function collectActions(string $parentId, bool $parentDeleted, array $childIds): array
    {
        $readOnly = $this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly();
        /** @var list<array{string, string}> $queue */
        $queue = array_map(static fn (string $childId): array => [$childId, $parentId], $childIds);
        $deleted = $parentDeleted ? [$parentId => true] : [];
        $visited = [];
        $actions = [];
        // the queue grows while it is walked
        for ($index = 0; isset($queue[$index]); ++$index) {
            [$id, $ownerId] = $queue[$index];
            if (isset($visited[$id])) {
                continue;
            }
            $label = $this->elementTypeService->resolveNodeLabel(Uuid::fromString($id));
            if (null === $label || in_array($label, self::KEPT_TYPES, true)) {
                continue;
            }

            if (isset($deleted[$ownerId])) {
                if ($this->isOwned($id, $label, $deleted)) {
                    continue;
                }
                $visited[$id] = true;
                $deleted[$id] = true;
                $actions[$id] = false;
                foreach ($this->getChildIds(Uuid::fromString($id)) as $childId) {
                    $queue[] = [$childId, $id];
                }
                continue;
            }

            // below an implicit folder, which stays
            $node = $this->repository->getNode(Uuid::fromString($id));
            // an element which is (also) owned by something else is not part of the content of this folder; it is
            // looked at again if it is reached through another owner
            if (null === $node || !$node->getKind()->isVisible() || $this->hasOtherOwner($id, $label, $deleted + [$ownerId => true])) {
                continue;
            }
            $visited[$id] = true;
            $kind = $node->getKind();
            if (WebDavNodeKind::FILE === $kind || WebDavNodeKind::FOLDER === $kind) {
                $deleted[$id] = true;
                $actions[$id] = false;
                $children = $this->getChildIds($node->id);
            } elseif ($readOnly) {
                continue;
            } else {
                if ($node->hasBinary) {
                    $actions[$id] = true;
                }
                $children = $kind->isCollection() ? $this->getVisibleChildIds($node->id) : [];
            }
            foreach ($children as $childId) {
                $queue[] = [$childId, $id];
            }
        }

        return $actions;
    }

    /**
     * Whether a user or group owns the element, directly or indirectly, through elements which are not deleted.
     *
     * @param array<string, true> $deletedIds
     */
    private function isOwned(string $elementId, string $label, array $deletedIds): bool
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf("MATCH path=(o)-[:OWNS*1..]->(c:%s {id: \$id})\n", CypherHelper::escapeIdentifier($label)).
            "WHERE (o:User OR o:Group) AND none(n IN nodes(path) WHERE n.id IN \$deletedIds)\n".
            'RETURN o.id LIMIT 1',
            ['id' => $elementId, 'deletedIds' => array_map(strval(...), array_keys($deletedIds))]
        ));

        return $result->count() > 0;
    }

    /**
     * @param array<string, true> $ownerIds
     */
    private function hasOtherOwner(string $elementId, string $label, array $ownerIds): bool
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf('MATCH (o)-[:OWNS]->(c:%s {id: $id}) WHERE NOT o.id IN $ownerIds RETURN o.id LIMIT 1', CypherHelper::escapeIdentifier($label)),
            ['id' => $elementId, 'ownerIds' => array_map(strval(...), array_keys($ownerIds))]
        ));

        return $result->count() > 0;
    }

    /**
     * @return list<string> ids of all nodes which the element owns directly
     */
    public function getChildIds(Uuid $parentId): array
    {
        $label = $this->elementTypeService->resolveNodeLabel($parentId);
        if (null === $label) {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf('MATCH (p:%s {id: $id})-[:OWNS]->(c) RETURN DISTINCT c.id AS id ORDER BY id', CypherHelper::escapeIdentifier($label)),
            ['id' => $parentId->toString()]
        ));

        $childIds = [];
        foreach ($result as $row) {
            /** @psalm-suppress MixedAssignment */
            $id = $row['id'];
            if (is_string($id)) {
                $childIds[] = $id;
            }
        }

        return $childIds;
    }

    /**
     * @return list<string>
     */
    public function getVisibleChildIds(Uuid $parentId): array
    {
        return array_values(array_map(
            static fn (WebDavNode $child): string => $child->id->toString(),
            array_filter($this->repository->getChildren($parentId), static fn (WebDavNode $child): bool => $child->getKind()->isVisible())
        ));
    }
}
