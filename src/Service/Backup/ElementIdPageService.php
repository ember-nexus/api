<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherHelper;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Iterates over the ids of all elements, type by type and in pages. Every page starts after the last id of the previous
 * one, which the id index of the type answers directly; skipping rows would get slower with every page.
 *
 * Pages map the ids of the elements to Neo4j's internal element ids. Queries which address elements by their internal id
 * need neither label nor type, so the same query, and its plan, works for all elements.
 */
class ElementIdPageService
{
    public const int PAGE_SIZE = 500;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getNodeLabels(): array
    {
        return $this->getStrings('CALL db.labels() YIELD label RETURN label AS value ORDER BY value');
    }

    /**
     * @return list<string>
     */
    public function getRelationTypes(): array
    {
        return $this->getStrings('CALL db.relationshipTypes() YIELD relationshipType RETURN relationshipType AS value ORDER BY value');
    }

    /**
     * Cheap, since it is answered by the count store; nodes with more labels are counted for each label.
     */
    public function countNodes(string $label): int
    {
        return $this->getCount(sprintf('MATCH (n:%s) RETURN count(n) AS value', CypherHelper::escapeIdentifier($label)));
    }

    public function countRelations(string $type): int
    {
        return $this->getCount(sprintf('MATCH ()-[r:%s]->() RETURN count(r) AS value', CypherHelper::escapeIdentifier($type)));
    }

    private function getCount(string $query): int
    {
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create($query)) as $row) {
            $value = $row->get('value');

            return is_int($value) ? $value : 0;
        }

        return 0; // @codeCoverageIgnore
    }

    /**
     * @param list<string> $ids ids of nodes with the label
     *
     * @return array<string, string> internal element id by id
     */
    public function getInternalNodeIds(string $label, array $ids): array
    {
        return $this->getIdMap(
            sprintf('MATCH (n:%s) WHERE n.id IN $ids RETURN n.id AS value, elementId(n) AS internalId', CypherHelper::escapeIdentifier($label)),
            ['ids' => $ids]
        );
    }

    /**
     * @return iterable<int, array<string, string>> pages of internal element ids by id, ordered by id
     */
    public function getNodeIdPages(string $label): iterable
    {
        return $this->getPages(sprintf(
            'MATCH (n:%s) WHERE n.id > $lastId AND labels(n)[0] = $type RETURN n.id AS value, elementId(n) AS internalId ORDER BY value LIMIT $limit',
            CypherHelper::escapeIdentifier($label)
        ), $label);
    }

    /**
     * @return iterable<int, array<string, string>> pages of internal element ids by id, ordered by id
     */
    public function getRelationIdPages(string $type): iterable
    {
        return $this->getPages(sprintf(
            'MATCH ()-[r:%s]->() WHERE r.id > $lastId AND type(r) = $type RETURN r.id AS value, elementId(r) AS internalId ORDER BY value LIMIT $limit',
            CypherHelper::escapeIdentifier($type)
        ), $type);
    }

    /**
     * @return iterable<int, array<string, string>>
     */
    private function getPages(string $query, string $type): iterable
    {
        $lastId = '';
        do {
            $ids = $this->getIdMap($query, ['lastId' => $lastId, 'type' => $type, 'limit' => self::PAGE_SIZE]);
            if ([] === $ids) {
                return;
            }
            $lastId = array_key_last($ids);
            $isFullPage = self::PAGE_SIZE === count($ids);
            yield $ids;
        } while ($isFullPage);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string>
     */
    private function getIdMap(string $query, array $parameters): array
    {
        $ids = [];
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create($query, $parameters)) as $row) {
            $ids[$this->requireString($row->get('value'))] = $this->requireString($row->get('internalId'));
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function getStrings(string $query): array
    {
        $values = [];
        foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create($query)) as $row) {
            $values[] = $this->requireString($row->get('value'));
        }

        return $values;
    }

    private function requireString(mixed $value): string
    {
        if (!is_string($value)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return a string, not %s.', get_debug_type($value))); // @codeCoverageIgnore
        }

        return $value;
    }
}
