<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\CypherRowHelper;
use App\Service\ElementTypeService;
use App\Type\FragmentGroup;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherDataStructures\Contract\NodeInterface;
use Syndesi\CypherDataStructures\Contract\RelationInterface;

/**
 * Builds the statements of bulk writes, one per combination of labels and type. Every statement returns the columns `id`
 * and `internalId` of what it wrote, so that items which were not written (e.g. because a node they need was deleted by
 * a concurrent request) are noticed.
 */
class BulkStatementFactory
{
    public function __construct(
        private ElementTypeService $elementTypeService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Creates nodes together with the `OWNS` relation from their owner, so that no node is ever left without one.
     *
     * @param list<array{node: FragmentGroup, owns: FragmentGroup}> $items
     *
     * @return list<Statement>
     */
    public function createOwnedNodes(Uuid $ownerId, array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $node = $this->requireNode($item['node']);
            $labels = '';
            foreach ($node->getLabels() as $label) {
                $labels .= ':'.CypherHelper::escapeIdentifier($label);
            }
            $rows[$labels][] = ['node' => $node->getProperties(), 'owns' => $this->requireRelation($item['owns'])->getProperties()];
        }

        $statements = [];
        foreach ($rows as $labels => $labelRows) {
            $statements[] = Statement::create(
                sprintf(
                    'MATCH (owner:%s {id: $ownerId}) UNWIND $rows AS row CREATE (node%s) SET node = row.node '.
                    'CREATE (owner)-[relation:OWNS]->(node) SET relation = row.owns '.
                    'WITH [[node.id, elementId(node)], [relation.id, elementId(relation)]] AS pairs UNWIND pairs AS pair RETURN pair[0] AS id, pair[1] AS internalId',
                    $this->getNodeLabel($ownerId),
                    $labels
                ),
                ['ownerId' => $ownerId->toString(), 'rows' => $labelRows]
            );
        }

        return $statements;
    }

    /**
     * @param list<FragmentGroup> $fragmentGroups
     *
     * @return list<Statement>
     */
    public function createRelations(array $fragmentGroups): array
    {
        $rows = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $relation = $this->requireRelation($fragmentGroup);
            [$startLabel, $startId] = $this->getEndpoint($relation->getStartNode());
            [$endLabel, $endId] = $this->getEndpoint($relation->getEndNode());
            $statement = sprintf(
                'UNWIND $rows AS row MATCH (startNode:%s {id: row.start}) MATCH (endNode:%s {id: row.end}) '.
                'CREATE (startNode)-[relation:%s]->(endNode) SET relation = row.properties '.
                'RETURN relation.id AS id, elementId(relation) AS internalId',
                $startLabel,
                $endLabel,
                CypherHelper::escapeIdentifier((string) $relation->getType())
            );
            $rows[$statement][] = ['start' => $startId, 'end' => $endId, 'properties' => $relation->getProperties()];
        }

        return $this->toStatements($rows);
    }

    /**
     * Sets the properties of existing elements, a property which is null is removed.
     *
     * @param list<FragmentGroup> $fragmentGroups
     *
     * @return list<Statement>
     */
    public function updateElements(array $fragmentGroups): array
    {
        $rows = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $fragment = $fragmentGroup->getCypherFragment();
            $properties = $fragment->getProperties();
            $id = CypherRowHelper::requireString($properties['id']);
            if ($fragment instanceof NodeInterface) {
                $statement = sprintf(
                    'UNWIND $rows AS row MATCH (element:%s {id: row.id}) SET element += row.properties '.
                    'RETURN element.id AS id, elementId(element) AS internalId',
                    CypherHelper::escapeIdentifier($fragment->getLabels()[0])
                );
                $rows[$statement][] = ['id' => $id, 'properties' => $properties];
                continue;
            }
            $statement = sprintf(
                'UNWIND $rows AS row %s SET element += row.properties RETURN element.id AS id, elementId(element) AS internalId',
                $this->getRelationMatch($fragment)
            );
            $rows[$statement][] = [...$this->getRelationRow($fragment), 'properties' => $properties];
        }

        return $this->toStatements($rows);
    }

    /**
     * Deletes elements which exist; relations before nodes, so that none is deleted twice. Relations are addressed by
     * their internal id: searching them from their ends is slow if both have very many relations.
     *
     * @param list<array{id: string, internalId: string}> $relations
     * @param list<FragmentGroup>                         $nodes
     *
     * @return list<Statement>
     */
    public function deleteElements(array $relations, array $nodes): array
    {
        $relationRows = [];
        if ([] !== $relations) {
            $relationRows[
                'UNWIND $rows AS row MATCH ()-[element]->() WHERE elementId(element) = row.internalId AND element.id = row.id '.
                'WITH element, row.id AS id DELETE element RETURN id, id AS internalId'
            ] = $relations;
        }

        $nodeRows = [];
        foreach ($nodes as $fragmentGroup) {
            $node = $this->requireNode($fragmentGroup);
            $statement = sprintf(
                'UNWIND $rows AS row MATCH (element:%s {id: row.id}) WITH element, row.id AS id DETACH DELETE element RETURN id, id AS internalId',
                CypherHelper::escapeIdentifier($node->getLabels()[0])
            );
            $nodeRows[$statement][] = ['id' => CypherRowHelper::requireString($node->getProperties()['id'])];
        }

        return [...$this->toStatements($relationRows), ...$this->toStatements($nodeRows)];
    }

    /**
     * Anchored on both ends, so that Neo4j searches the relations of the end with fewer of them: one end alone can be a
     * node with very many relations, like a user and what they own.
     */
    private function getRelationMatch(RelationInterface $relation): string
    {
        [$startLabel] = $this->getEndpoint($relation->getStartNode());
        [$endLabel] = $this->getEndpoint($relation->getEndNode());

        return sprintf(
            'MATCH (start:%s {id: row.start}) MATCH (end:%s {id: row.end}) MATCH (start)-[element:%s {id: row.id}]->(end)',
            $startLabel,
            $endLabel,
            CypherHelper::escapeIdentifier((string) $relation->getType())
        );
    }

    /**
     * @return array{id: string, start: string, end: string}
     */
    private function getRelationRow(RelationInterface $relation): array
    {
        return [
            'id' => CypherRowHelper::requireString($relation->getProperties()['id']),
            'start' => $this->getEndpoint($relation->getStartNode())[1],
            'end' => $this->getEndpoint($relation->getEndNode())[1],
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rowsByStatement
     *
     * @return list<Statement>
     */
    private function toStatements(array $rowsByStatement): array
    {
        $statements = [];
        foreach ($rowsByStatement as $statement => $rows) {
            $statements[] = Statement::create($statement, ['rows' => $rows]);
        }

        return $statements;
    }

    /**
     * @return array{string, string} escaped label and id
     */
    private function getEndpoint(?NodeInterface $node): array
    {
        $id = CypherRowHelper::requireString($node?->getIdentifiers()['id'] ?? null);

        return [$this->getNodeLabel(Uuid::fromString($id)), $id];
    }

    private function getNodeLabel(Uuid $nodeId): string
    {
        $label = $this->elementTypeService->resolveNodeLabel($nodeId)
            ?? throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Node with id '%s' does not exist anymore.", $nodeId->toString()));

        return CypherHelper::escapeIdentifier($label);
    }

    private function requireNode(FragmentGroup $fragmentGroup): NodeInterface
    {
        $fragment = $fragmentGroup->getCypherFragment();

        return $fragment instanceof NodeInterface ? $fragment : throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected a node fragment.'); // @codeCoverageIgnore
    }

    private function requireRelation(FragmentGroup $fragmentGroup): RelationInterface
    {
        $fragment = $fragmentGroup->getCypherFragment();

        return $fragment instanceof RelationInterface ? $fragment : throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected a relation fragment.'); // @codeCoverageIgnore
    }
}
