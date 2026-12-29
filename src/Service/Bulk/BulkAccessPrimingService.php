<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\AccessGrantingRelationTypeHelper;
use App\Helper\CypherHelper;
use App\Security\AccessChecker;
use App\Service\AccessResultCacheService;
use App\Service\ElementTypeService;
use App\Type\AccessType;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Checks the access to many elements with few queries, before the checks of the single elements run. Only granted access
 * is remembered, everything else is checked for every element on its own, so the answers are the same as without this.
 */
class BulkAccessPrimingService
{
    public function __construct(
        private AccessChecker $accessChecker,
        private AccessResultCacheService $accessResultCacheService,
        private ElementTypeService $elementTypeService,
        private CypherEntityManager $cypherEntityManager,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @param list<Uuid> $nodeIds other ids are ignored
     *
     * @return array<string, true> ids of the nodes to which the user holds the access without any condition
     */
    public function primeNodes(Uuid $userId, array $nodeIds, AccessType $accessType): array
    {
        $idsByLabel = [];
        foreach ($this->elementTypeService->resolveMany($nodeIds) as $id => $resolved) {
            if (null !== $resolved && $resolved->isNode()) {
                $idsByLabel[$resolved->getType()][] = $id;
            }
        }
        $granted = [];
        foreach ($idsByLabel as $label => $ids) {
            foreach ($this->accessChecker->rememberUnconditionalAccessToNodes($userId, $label, $ids, $accessType) as $id) {
                $granted[$id] = true;
            }
        }

        return $granted;
    }

    /**
     * Changing and deleting a relation needs the access to its start node and read access to its end node, see
     * {@see AccessChecker::hasWriteAccessToRelation()}.
     *
     * @param list<Uuid> $relationIds other ids are ignored
     *
     * @return array<string, array{type: string, startId: string, endId: string, internalId: string}> the existing relations by id
     */
    public function primeRelations(Uuid $userId, array $relationIds, AccessType $accessType): array
    {
        $idsByType = [];
        foreach ($this->elementTypeService->resolveMany($relationIds) as $id => $resolved) {
            if (null !== $resolved && $resolved->isRelation()) {
                $idsByType[$resolved->getType()][] = $id;
            }
        }
        $relations = [];
        foreach ($idsByType as $type => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf(
                    'UNWIND $ids AS id MATCH (start)-[relation:%s {id: id}]->(end) RETURN id, start.id AS startId, end.id AS endId, elementId(relation) AS internalId',
                    CypherHelper::escapeIdentifier($type)
                ),
                ['ids' => $ids]
            ));
            foreach ($result as $row) {
                $id = $row->get('id');
                $startId = $row->get('startId');
                $endId = $row->get('endId');
                $internalId = $row->get('internalId');
                if (!is_string($id) || !is_string($startId) || !is_string($endId) || !is_string($internalId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected cypher response to return properties id, startId, endId and internalId as string.'); // @codeCoverageIgnore
                }
                $relations[$id] = ['type' => $type, 'startId' => $startId, 'endId' => $endId, 'internalId' => $internalId];
            }
        }
        if ([] === $relations) {
            return [];
        }

        $startIds = $this->primeNodes($userId, $this->toUuids(array_column($relations, 'startId')), $accessType);
        $endIds = $this->primeNodes($userId, $this->toUuids(array_column($relations, 'endId')), AccessType::READ);
        foreach ($relations as $id => $relation) {
            // changing a grant relation follows other rules, which the single check applies
            if (AccessType::UPDATE === $accessType && AccessGrantingRelationTypeHelper::isAccessGrantingRelationType($relation['type'])) {
                continue;
            }
            if (isset($startIds[$relation['startId']], $endIds[$relation['endId']])) {
                $this->accessResultCacheService->set($userId, Uuid::fromString($id), $accessType, true);
            }
        }

        return $relations;
    }

    /**
     * @param array<string> $ids
     *
     * @return list<Uuid>
     */
    private function toUuids(array $ids): array
    {
        return array_values(array_map(Uuid::fromString(...), array_unique($ids)));
    }
}
