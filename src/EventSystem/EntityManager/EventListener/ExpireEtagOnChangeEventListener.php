<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPostDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\EventSystem\EntityManager\Event\ElementPreDeleteEvent;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Helper\CypherHelper;
use App\Service\AppStateService;
use App\Service\ElementTypeService;
use App\Type\AppStateType;
use App\Type\RedisKey;
use App\Type\Uuid;
use Exception;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Types\CypherList;
use Predis\Client;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * A node's cascading `DETACH DELETE` never dispatches delete events for the relations it removes, so a delete path
 * that doesn't delete each relation individually first would silently skip expiring their endpoints' ETag cache
 * keys - a latent hazard today, since every current delete path happens to delete relations one by one before the
 * node.
 */
class ExpireEtagOnChangeEventListener
{
    /**
     * Collected before the delete (elements can't be looked up afterwards) and expired only after it, since a
     * concurrent read beforehand would just cache the ETag again.
     *
     * @var array<string, RedisKey[]>
     */
    private array $redisEtagKeysToExpireAfterDelete = [];

    public function __construct(
        private Client $redisClient,
        private CypherEntityManager $cypherEntityManager,
        private RedisKeyFactory $redisKeyTypeFactory,
        private AppStateService $appStateService,
        private ElementTypeService $elementTypeService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPostCreateEvent(ElementPostCreateEvent $event): void
    {
        if ($event->isBatched()) {
            return;
        }
        $this->handleCreatedElement($event);
    }

    #[AsEventListener]
    public function onElementPostMergeEvent(ElementPostMergeEvent $event): void
    {
        if ($event->isBatched()) {
            return;
        }
        $this->handleEvent($event);
    }

    #[AsEventListener]
    public function onElementPreDeleteEvent(ElementPreDeleteEvent $event): void
    {
        if ($event->isBatched()) {
            return;
        }
        $this->handleEvent($event);
    }

    #[AsEventListener]
    public function onElementPostDeleteEvent(ElementPostDeleteEvent $event): void
    {
        if ($event->isBatched()) {
            return;
        }
        $elementId = $event->getElement()->getId();
        if (null === $elementId) {
            return;
        }
        $key = $elementId->toString();
        $redisEtagKeysToExpire = $this->redisEtagKeysToExpireAfterDelete[$key] ?? [
            $this->redisKeyTypeFactory->getEtagElementRedisKey($elementId),
            $this->redisKeyTypeFactory->getEtagFileRedisKey($elementId),
        ];
        unset($this->redisEtagKeysToExpireAfterDelete[$key]);
        foreach ($redisEtagKeysToExpire as $redisEtagKeyToExpire) {
            $this->redisClient->expire((string) $redisEtagKeyToExpire, 0);
        }
    }

    /**
     * A created element has no neighbours yet apart from those created together with it, and each of those relations
     * expires the collections of its own endpoints. So a created relation only needs what it carries itself, and a
     * created node only needs the users whose index collection it appears in; nothing but the latter has to be
     * queried, which is what the generic handling for merged and deleted elements can't assume.
     */
    private function handleCreatedElement(ElementPostCreateEvent $event): void
    {
        if (AppStateType::LOADING_BACKUP === $this->appStateService->getAppState()) {
            // see handleEvent()
            return;
        }
        $element = $event->getElement();
        $elementId = $element->getId();
        if (null === $elementId) {
            throw new Exception('Unable to expire etag for element with no identifier.');
        }

        /**
         * @var RedisKey[] $redisEtagKeysToExpire
         */
        $redisEtagKeysToExpire = [
            $this->redisKeyTypeFactory->getEtagElementRedisKey($elementId),
            // the file ETag depends on the element's name, its file property and its ETag
            $this->redisKeyTypeFactory->getEtagFileRedisKey($elementId),
        ];

        if ($element instanceof RelationElementInterface) {
            $startId = $element->getStart();
            $endId = $element->getEnd();
            if (null !== $startId) {
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagRelatedCollectionRedisKey($startId);
            }
            if (null !== $endId) {
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagRelatedCollectionRedisKey($endId);
            }
            if ('OWNS' === $element->getType()) {
                if (null !== $endId) {
                    $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagParentsCollectionRedisKey($endId);
                }
                if (null !== $startId) {
                    $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagChildrenCollectionRedisKey($startId);
                }
            }
        } else {
            foreach ($this->getUserIdsWithIndexAccessToNode($element, $elementId) as $userId) {
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagIndexCollectionRedisKey($userId);
            }
        }

        foreach ($redisEtagKeysToExpire as $redisEtagKeyToExpire) {
            $this->redisClient->expire((string) $redisEtagKeyToExpire, 0);
        }
    }

    /**
     * @return Uuid[]
     */
    private function getUserIdsWithIndexAccessToNode(NodeElementInterface $node, Uuid $nodeId): array
    {
        $label = $node->getLabel();
        if (null === $label) {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (node:'.CypherHelper::escapeIdentifier($label)." {id: \$elementId})\n".
                "RETURN COLLECT {\n".
                "    MATCH (node)<-[:OWNS]-()<-[:IS_IN_GROUP*0..]-(user:User)\n".
                "    RETURN user.id\n".
                '} as indexList',
            [
                'elementId' => $nodeId->toString(),
            ]
        ));
        if (1 !== count($result)) {
            return [];
        }
        $rawIndexList = $result[0]['indexList'];
        if (!($rawIndexList instanceof CypherList)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property indexList as CypherList, not %s.', get_debug_type($rawIndexList))); // @codeCoverageIgnore
        }
        $userIds = [];
        foreach ($rawIndexList as $userId) {
            if (!is_string($userId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property indexList.item as string, not %s.', get_debug_type($userId))); // @codeCoverageIgnore
            }
            $userIds[] = Uuid::fromString($userId);
        }

        return $userIds;
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function handleEvent(ElementPostCreateEvent|ElementPostMergeEvent|ElementPreDeleteEvent $event): void
    {
        if (AppStateType::LOADING_BACKUP === $this->appStateService->getAppState()) {
            // loading a backup requires an empty database and flushes Redis once it is done, so there is no cached ETag
            // which could become stale; looking up each element's neighbours instead is expensive for bulk imports
            return;
        }
        $elementId = $event->getElement()->getId();
        if (null === $elementId) {
            throw new Exception('Unable to expire etag for element with no identifier.');
        }

        $redisEtagKeysToExpire = [];
        /**
         * @var RedisKey[] $redisEtagKeysToExpire
         */
        $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagElementRedisKey($elementId);
        // the file ETag depends on the element's name, its file property and its ETag
        $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagFileRedisKey($elementId);

        $resolved = $this->elementTypeService->resolve($elementId);
        $nodeLabel = null !== $resolved && $resolved->isNode() ? CypherHelper::escapeIdentifier($resolved->getType()) : null;
        $relationType = null !== $resolved && $resolved->isRelation() ? CypherHelper::escapeIdentifier($resolved->getType()) : null;

        $result = null === $nodeLabel ? null : $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (node:'.$nodeLabel." {id: \$elementId})\n".
                "RETURN COLLECT {\n".
                "    MATCH (node)-[:OWNS]->(children)\n".
                "    RETURN children.id\n".
                "} as childrenList, COLLECT {\n".
                "    MATCH (parents)-[:OWNS]->(node)\n".
                "    RETURN parents.id\n".
                "} as parentsList, COLLECT {\n".
                "    MATCH (node)-[]-(related)\n".
                "    RETURN related.id\n".
                "} as relatedList, COLLECT {\n".
                "    MATCH (node)<-[:OWNS]-()<-[:IS_IN_GROUP*0..]-(user:User)\n".
                "    RETURN user.id\n".
                '} as indexList',
            [
                'elementId' => $elementId->toString(),
            ]
        ));

        if (null !== $result && 1 === count($result)) {
            $rawChildrenList = $result[0]['childrenList'];
            if (!($rawChildrenList instanceof CypherList)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property childrenList as CypherList, not %s.', get_debug_type($rawChildrenList))); // @codeCoverageIgnore
            }
            foreach ($rawChildrenList as $childId) {
                if (!is_string($childId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property childrenList.item as string, not %s.', get_debug_type($childId))); // @codeCoverageIgnore
                }
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagParentsCollectionRedisKey(Uuid::fromString($childId));
            }
            $rawParentsList = $result[0]['parentsList'];
            if (!($rawParentsList instanceof CypherList)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property parentsList as CypherList, not %s.', get_debug_type($rawParentsList))); // @codeCoverageIgnore
            }
            foreach ($rawParentsList as $parentId) {
                if (!is_string($parentId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property parentsList.item as string, not %s.', get_debug_type($parentId))); // @codeCoverageIgnore
                }
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagChildrenCollectionRedisKey(Uuid::fromString($parentId));
            }
            $rawRelatedList = $result[0]['relatedList'];
            if (!($rawRelatedList instanceof CypherList)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property relatedList as CypherList, not %s.', get_debug_type($rawRelatedList))); // @codeCoverageIgnore
            }
            foreach ($rawRelatedList as $centerId) {
                if (!is_string($centerId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property relatedList.item as string, not %s.', get_debug_type($centerId))); // @codeCoverageIgnore
                }
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagRelatedCollectionRedisKey(Uuid::fromString($centerId));
            }
            $rawIndexList = $result[0]['indexList'];
            if (!($rawIndexList instanceof CypherList)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property indexList as CypherList, not %s.', get_debug_type($rawIndexList))); // @codeCoverageIgnore
            }
            foreach ($rawIndexList as $userId) {
                if (!is_string($userId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property indexList.item as string, not %s.', get_debug_type($userId))); // @codeCoverageIgnore
                }
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagIndexCollectionRedisKey(Uuid::fromString($userId));
            }
        }

        $result = null === $relationType ? null : $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (start)-[relation:'.$relationType." {id: \$elementId}]->(end)\n".
                'RETURN start.id, type(relation) as type, end.id',
            [
                'elementId' => $elementId->toString(),
            ]
        ));

        if (null !== $result && 1 === count($result)) {
            $rawStartId = $result[0]['start.id'];
            if (!is_string($rawStartId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property start.id as string, not %s.', get_debug_type($rawStartId))); // @codeCoverageIgnore
            }
            $rawEndId = $result[0]['end.id'];
            if (!is_string($rawEndId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property end.id as string, not %s.', get_debug_type($rawEndId))); // @codeCoverageIgnore
            }
            $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagRelatedCollectionRedisKey(Uuid::fromString($rawStartId));
            $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagRelatedCollectionRedisKey(Uuid::fromString($rawEndId));
            if ('OWNS' === $result[0]['type']) {
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagParentsCollectionRedisKey(Uuid::fromString($rawEndId));
                $redisEtagKeysToExpire[] = $this->redisKeyTypeFactory->getEtagChildrenCollectionRedisKey(Uuid::fromString($rawStartId));
            }
        }

        if ($event instanceof ElementPreDeleteEvent) {
            $this->redisEtagKeysToExpireAfterDelete[$elementId->toString()] = $redisEtagKeysToExpire;

            return;
        }

        foreach ($redisEtagKeysToExpire as $redisEtagKeyToExpire) {
            $this->redisClient->expire((string) $redisEtagKeyToExpire, 0);
        }
    }
}
