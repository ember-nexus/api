<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Helper\CypherHelper;
use App\Service\ElementTypeService;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Graph queries of `MOVE`. All of them ignore access, which the caller has to check.
 */
class WebDavMoveRepository
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementTypeService $elementTypeService,
    ) {
    }

    /**
     * @return list<Uuid> ids of the `OWNS` relations from the parent to the child
     */
    public function getOwnsRelationIds(Uuid $parentId, Uuid $childId): array
    {
        return $this->getIds(
            $childId,
            'MATCH (p {id: $otherId})-[r:OWNS]->(n:%s {id: $id}) RETURN r.id AS id ORDER BY id',
            ['otherId' => $parentId->toString()]
        );
    }

    /**
     * @return list<Uuid> ids of the nodes which own the element directly
     */
    public function getOwnerIds(Uuid $elementId): array
    {
        return $this->getIds($elementId, 'MATCH (p)-[:OWNS]->(:%s {id: $id}) RETURN DISTINCT p.id AS id ORDER BY id');
    }

    /**
     * @return list<Uuid> ids of the nodes which the element owns directly
     */
    public function getChildIds(Uuid $elementId): array
    {
        return $this->getIds($elementId, 'MATCH (:%s {id: $id})-[:OWNS]->(c) RETURN DISTINCT c.id AS id ORDER BY id');
    }

    public function hasState(Uuid $elementId): bool
    {
        return [] !== $this->getIds($elementId, 'MATCH (:%s {id: $id})-[:HAS_STATE]->(s) RETURN s.id AS id LIMIT 1');
    }

    /**
     * @return list<Uuid> ids of the relations which start or end at the element
     */
    public function getRelationIds(Uuid $elementId, int $limit): array
    {
        return $this->getIds($elementId, sprintf('MATCH (:%%s {id: $id})-[r]-() RETURN DISTINCT r.id AS id ORDER BY id LIMIT %d', $limit));
    }

    /**
     * @return list<string>|null ids of the elements on the shortest chain of `OWNS` relations from one element to
     *                           another one, including both; null if there is none
     */
    public function findOwnershipPath(Uuid $fromId, Uuid $toId): ?array
    {
        if ($fromId->toString() === $toId->toString()) {
            return [$fromId->toString()];
        }
        $fromLabel = $this->elementTypeService->resolveNodeLabel($fromId);
        $toLabel = $this->elementTypeService->resolveNodeLabel($toId);
        if (null === $fromLabel || null === $toLabel) {
            return null;
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf(
                "MATCH (a:%s {id: \$fromId}), (b:%s {id: \$toId})\n".
                "MATCH path = shortestPath((a)-[:OWNS*1..]->(b))\n".
                'RETURN [n IN nodes(path) | n.id] AS ids',
                CypherHelper::escapeIdentifier($fromLabel),
                CypherHelper::escapeIdentifier($toLabel)
            ),
            ['fromId' => $fromId->toString(), 'toId' => $toId->toString()]
        ));
        if (0 === $result->count()) {
            return null;
        }
        /** @var iterable<mixed> $rawIds */
        $rawIds = $result->first()->get('ids');
        $ids = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawIds as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether the user owns the element through a chain of `OWNS` relations, their own or one of a group they are in.
     * Other access relations do not count.
     */
    public function isOwnedByUser(Uuid $userId, Uuid $elementId): bool
    {
        return [] !== $this->getIds(
            $elementId,
            'MATCH (u:User {id: $otherId}), (n:%s {id: $id}) WHERE EXISTS { (u)-[:IS_IN_GROUP*0..]->()-[:OWNS*1..]->(n) } RETURN n.id AS id',
            ['otherId' => $userId->toString()]
        );
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<Uuid>
     */
    private function getIds(Uuid $elementId, string $query, array $parameters = []): array
    {
        $label = $this->elementTypeService->resolveNodeLabel($elementId);
        if (null === $label) {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf($query, CypherHelper::escapeIdentifier($label)),
            ['id' => $elementId->toString()] + $parameters
        ));
        $ids = [];
        foreach ($result as $row) {
            /** @psalm-suppress MixedAssignment */
            $id = $row['id'];
            if (is_string($id)) {
                $ids[] = Uuid::fromString($id);
            }
        }

        return $ids;
    }
}
