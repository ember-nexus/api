<?php

declare(strict_types=1);

namespace App\Service\Lock;

use App\Helper\CypherHelper;
use App\Service\ElementTypeService;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Traversable;

/**
 * The elements above and below an element along `OWNS` relations, for locks of depth infinity and locks below folders.
 * Callers only ask while such locks exist at all. Above an element are few others, their ids are looked up in the lock
 * index. Below it can be many, so a small index is handed to the graph instead, which only returns the matches.
 */
class ElementLockTreeService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementTypeService $elementTypeService,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getAncestorIds(Uuid $elementId): array
    {
        return $this->getIds('MATCH (other)-[:OWNS*1..]->(:%s {id: $id}) RETURN DISTINCT other.id AS id', $elementId);
    }

    /**
     * The ancestors of many elements, with one query per label.
     *
     * @param list<Uuid> $elementIds
     *
     * @return array<string, list<string>> ancestor ids by element id, elements without ancestors are left out
     */
    public function getAncestorIdsMany(array $elementIds): array
    {
        return $this->getIdsMany('UNWIND $elementIds AS elementId MATCH (:%s {id: elementId})<-[:OWNS*1..]-(other) RETURN elementId, collect(DISTINCT other.id) AS ids', $elementIds);
    }

    /**
     * The descendants of many elements, with one query per label.
     *
     * @param list<Uuid>        $elementIds
     * @param list<string>|null $candidates if given, only these are returned
     *
     * @return array<string, list<string>> descendant ids by element id, elements without descendants are left out
     */
    public function getDescendantIdsMany(array $elementIds, ?array $candidates = null): array
    {
        if ([] === $candidates) {
            return [];
        }
        $filter = null === $candidates ? '' : ' WHERE other.id IN $candidates';

        return $this->getIdsMany('UNWIND $elementIds AS elementId MATCH (:%s {id: elementId})-[:OWNS*1..]->(other)'.$filter.' RETURN elementId, collect(DISTINCT other.id) AS ids', $elementIds, $candidates ?? []);
    }

    /**
     * @param list<Uuid>   $elementIds
     * @param list<string> $candidates
     *
     * @return array<string, list<string>>
     */
    private function getIdsMany(string $query, array $elementIds, array $candidates = []): array
    {
        $idsByLabel = [];
        foreach ($this->elementTypeService->resolveMany($elementIds) as $id => $resolved) {
            // relations have no `OWNS` neighbourhood
            if (null !== $resolved && $resolved->isNode()) {
                $idsByLabel[$resolved->getType()][] = $id;
            }
        }
        $idsByElement = [];
        foreach ($idsByLabel as $label => $ids) {
            $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf($query, CypherHelper::escapeIdentifier($label)),
                ['elementIds' => $ids, 'candidates' => $candidates]
            ));
            foreach ($result as $row) {
                $elementId = $row->get('elementId');
                $otherIds = $row->get('ids');
                if (is_string($elementId) && $otherIds instanceof Traversable) {
                    $idsByElement[$elementId] = array_values(array_filter(iterator_to_array($otherIds), is_string(...)));
                }
            }
        }

        return $idsByElement;
    }

    /**
     * @param list<string>|null $candidates if given, only these are returned
     *
     * @return list<string>
     */
    public function getDescendantIds(Uuid $elementId, ?array $candidates = null): array
    {
        if ([] === $candidates) {
            return [];
        }
        $filter = null === $candidates ? '' : ' WHERE other.id IN $ids';

        return $this->getIds('MATCH (:%s {id: $id})-[:OWNS*1..]->(other)'.$filter.' RETURN DISTINCT other.id AS id', $elementId, $candidates ?? []);
    }

    /**
     * The ancestors which the children of an element have besides it, through their other owners.
     *
     * @return array<string, list<string>> ancestor ids by child id
     */
    public function getOtherAncestorIdsOfChildren(Uuid $parentId): array
    {
        $label = $this->elementTypeService->resolveNodeLabel($parentId);
        if (null === $label) {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf('MATCH (:%s {id: $id})-[:OWNS]->(child)<-[:OWNS*1..]-(other) RETURN child.id AS child, collect(DISTINCT other.id) AS ids', CypherHelper::escapeIdentifier($label)),
            ['id' => $parentId->toString()]
        ));
        $ancestors = [];
        foreach ($result as $row) {
            $child = $row->get('child');
            $ids = $row->get('ids');
            if (is_string($child) && $ids instanceof Traversable) {
                foreach (array_filter(iterator_to_array($ids), is_string(...)) as $id) {
                    $ancestors[$child][] = $id;
                }
            }
        }

        return $ancestors;
    }

    /**
     * @param list<string> $candidates
     *
     * @return list<string>
     */
    private function getIds(string $query, Uuid $elementId, array $candidates = []): array
    {
        // relations have no `OWNS` neighbourhood
        $label = $this->elementTypeService->resolveNodeLabel($elementId);
        if (null === $label) {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf($query, CypherHelper::escapeIdentifier($label)),
            ['id' => $elementId->toString(), 'ids' => $candidates]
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
