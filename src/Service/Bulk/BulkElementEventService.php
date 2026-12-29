<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Factory\Type\RedisKeyFactory;
use App\Helper\CypherHelper;
use App\Helper\CypherRowHelper;
use App\Security\AccessChecker;
use App\Service\PendingSearchDocumentService;
use App\Type\AccessType;
use App\Type\RedisKey;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Predis\Client as RedisClient;
use Predis\ClientContextInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Does for many elements at once what the listeners of the events of single writes do per element: expiring ETags and
 * calculating the search access. Bulk writes mark their events as batched, so that those listeners skip them.
 */
class BulkElementEventService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private AccessChecker $accessChecker,
        private PendingSearchDocumentService $pendingSearchDocumentService,
    ) {
    }

    /**
     * Adds the groups and users with search access to the pending search documents of created elements.
     *
     * @param array<string, string> $internalIds internal ids of the created elements by id
     * @param list<string>          $nodeIds
     * @param list<string>          $relationIds
     */
    public function addSearchAccess(array $internalIds, array $nodeIds, array $relationIds): void
    {
        foreach (['node' => $nodeIds, 'relation' => $relationIds] as $kind => $ids) {
            if ([] === $ids) {
                continue;
            }
            $internal = array_values(array_intersect_key($internalIds, array_flip($ids)));
            $access = 'node' === $kind
                ? $this->accessChecker->getDirectAccessToNodes($internal, AccessType::SEARCH)
                : $this->accessChecker->getDirectAccessToRelations($internal, AccessType::SEARCH);
            foreach ($ids as $id) {
                $this->pendingSearchDocumentService->get($id)?->addProperties([
                    '_groupsWithSearchAccess' => $access[$id]['groups'] ?? [],
                    '_usersWithSearchAccess' => $access[$id]['users'] ?? [],
                ]);
            }
        }
    }

    /**
     * A created element has no neighbours yet apart from those created with it, and each of those relations expires the
     * collections of its own ends.
     *
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     */
    public function expireEtagsOfCreatedElements(array $elements): void
    {
        $keys = [];
        $nodeIds = [];
        foreach ($elements as $element) {
            $keys = [...$keys, ...$this->getKeysOfElement($element)];
            $id = $element->getId();
            if ($element instanceof NodeElementInterface && null !== $id) {
                $nodeIds[(string) $element->getLabel()][] = $id->toString();
            }
        }
        foreach ($nodeIds as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                'UNWIND $ids AS id MATCH (node:'.CypherHelper::escapeIdentifier($label)." {id: id})\n".
                'MATCH (node)<-[:OWNS]-()<-[:IS_IN_GROUP*0..]-(user:User) RETURN DISTINCT user.id AS userId',
                ['ids' => $ids]
            ));
            foreach ($result as $row) {
                $keys[] = $this->redisKeyFactory->getEtagIndexCollectionRedisKey(Uuid::fromString(CypherRowHelper::requireString($row->get('userId'))));
            }
        }
        $this->expire($keys);
    }

    /**
     * The keys which become stale if existing elements are changed or deleted. For deletions they have to be collected
     * before and expired after it: the neighbours can't be looked up afterwards.
     *
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     *
     * @return list<RedisKey>
     */
    public function getEtagKeysOfExistingElements(array $elements): array
    {
        $keys = [];
        $nodeIds = [];
        foreach ($elements as $element) {
            $keys = [...$keys, ...$this->getKeysOfElement($element)];
            $id = $element->getId();
            if ($element instanceof NodeElementInterface && null !== $id) {
                $nodeIds[(string) $element->getLabel()][] = $id->toString();
            }
        }
        foreach ($nodeIds as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                'UNWIND $ids AS id MATCH (node:'.CypherHelper::escapeIdentifier($label)." {id: id})\n".
                "RETURN COLLECT { MATCH (node)-[:OWNS]->(children) RETURN children.id } AS childrenList,\n".
                "  COLLECT { MATCH (parents)-[:OWNS]->(node) RETURN parents.id } AS parentsList,\n".
                "  COLLECT { MATCH (node)-[]-(related) RETURN related.id } AS relatedList,\n".
                '  COLLECT { MATCH (node)<-[:OWNS]-()<-[:IS_IN_GROUP*0..]-(user:User) RETURN user.id } AS indexList',
                ['ids' => $ids]
            ));
            foreach ($result as $row) {
                foreach ([
                    'childrenList' => $this->redisKeyFactory->getEtagParentsCollectionRedisKey(...),
                    'parentsList' => $this->redisKeyFactory->getEtagChildrenCollectionRedisKey(...),
                    'relatedList' => $this->redisKeyFactory->getEtagRelatedCollectionRedisKey(...),
                    'indexList' => $this->redisKeyFactory->getEtagIndexCollectionRedisKey(...),
                ] as $column => $createKey) {
                    /** @var iterable<string> $neighbourIds */
                    $neighbourIds = $row->get($column);
                    foreach ($neighbourIds as $neighbourId) {
                        $keys[] = $createKey(Uuid::fromString($neighbourId));
                    }
                }
            }
        }

        return $keys;
    }

    /**
     * @param list<RedisKey> $keys
     */
    public function expire(array $keys): void
    {
        $unique = [];
        foreach ($keys as $key) {
            $unique[(string) $key] = true;
        }
        if ([] === $unique) {
            return;
        }
        $names = array_keys($unique);
        $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($names): void {
            foreach ($names as $name) {
                $pipe->expire($name, 0);
            }
        });
    }

    /**
     * @return list<RedisKey> the keys of the element itself and, for a relation, of the collections of its ends
     */
    private function getKeysOfElement(NodeElementInterface|RelationElementInterface $element): array
    {
        $id = $element->getId();
        if (null === $id) {
            return [];
        }
        $keys = [
            $this->redisKeyFactory->getEtagElementRedisKey($id),
            // the file ETag depends on the element's name, its file property and its ETag
            $this->redisKeyFactory->getEtagFileRedisKey($id),
        ];
        if (!($element instanceof RelationElementInterface)) {
            return $keys;
        }
        $startId = $element->getStart();
        $endId = $element->getEnd();
        if (null === $startId || null === $endId) {
            return $keys;
        }
        $keys[] = $this->redisKeyFactory->getEtagRelatedCollectionRedisKey($startId);
        $keys[] = $this->redisKeyFactory->getEtagRelatedCollectionRedisKey($endId);
        if ('OWNS' === $element->getType()) {
            $keys[] = $this->redisKeyFactory->getEtagParentsCollectionRedisKey($endId);
            $keys[] = $this->redisKeyFactory->getEtagChildrenCollectionRedisKey($startId);
        }

        return $keys;
    }
}
