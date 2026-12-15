<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\ElasticsearchClientHelper;
use App\Type\FragmentGroup;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherDataStructures\Contract\NodeInterface;
use Syndesi\CypherDataStructures\Contract\RelationInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticDataStructures\Contract\DocumentInterface as ElasticDocumentInterface;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * Writes many new elements with one statement per type and database, the entity managers need one round trip for every
 * element and database instead. No events of the entity managers are dispatched.
 */
class BulkElementWriterService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private ElementIdPageService $elementIdPageService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Writes the graph and document store parts. Nodes are written first, so that relations of the same batch find them.
     * Like the entity manager, a relation whose start or end node does not exist is silently not created in the graph.
     *
     * @param list<FragmentGroup> $fragmentGroups
     */
    public function createElements(array $fragmentGroups): void
    {
        /** @var array<string, list<array<string, mixed>>> $nodeRows by statement */
        $nodeRows = [];
        /** @var list<RelationInterface> $relations */
        $relations = [];
        /** @var array<string, list<array<string, mixed>>> $documents by collection */
        $documents = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $cypherFragment = $fragmentGroup->getCypherFragment();
            if ($cypherFragment instanceof NodeInterface) {
                $nodeRows[$this->getNodeStatement($cypherFragment)][] = $cypherFragment->getProperties();
            } else {
                $relations[] = $cypherFragment;
            }
            $mongoFragment = $fragmentGroup->getMongoFragment();
            // a property which is null is not stored
            $documents[$this->requireCollection($mongoFragment->getCollection())][] = array_filter($mongoFragment->getProperties(), static fn (mixed $value): bool => null !== $value);
        }

        $this->writeRows($nodeRows);
        $this->writeRows($this->getRelationRows($relations));
        foreach ($documents as $collection => $collectionDocuments) {
            $this->mongoEntityManager->getClient()
                ->selectDatabase((string) $this->mongoEntityManager->getDatabase())
                ->selectCollection($collection)
                ->insertMany($collectionDocuments);
        }
    }

    /**
     * @param list<ElasticDocumentInterface> $documents
     */
    public function createSearchDocuments(array $documents): void
    {
        $body = [];
        foreach ($documents as $document) {
            $properties = $document->getProperties();
            unset($properties['_id']);
            $body[] = ['index' => $this->getDocumentAddress($document)];
            $body[] = array_filter($properties, static fn (mixed $value): bool => null !== $value);
        }
        $this->sendBulk($body);
    }

    /**
     * Sets the properties of the documents, creating documents which don't exist yet. The properties must not be null.
     *
     * @param list<ElasticDocumentInterface> $documents
     */
    public function mergeSearchDocuments(array $documents): void
    {
        $body = [];
        foreach ($documents as $document) {
            $properties = $document->getProperties();
            unset($properties['_id']);
            $body[] = ['update' => $this->getDocumentAddress($document)];
            $body[] = ['doc' => (object) $properties, 'doc_as_upsert' => true];
        }
        $this->sendBulk($body);
    }

    /**
     * @return array{_index: string, _id: string}
     */
    private function getDocumentAddress(ElasticDocumentInterface $document): array
    {
        $index = $document->getIndex();
        $identifier = $document->getIdentifier();
        if (null === $index || !is_string($identifier)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Search document requires an index and an identifier.'); // @codeCoverageIgnore
        }

        return ['_index' => $index, '_id' => $identifier];
    }

    private function requireCollection(?string $collection): string
    {
        return $collection ?? throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Document requires a collection.'); // @codeCoverageIgnore
    }

    private function getNodeStatement(NodeInterface $node): string
    {
        $labels = '';
        foreach ($node->getLabels() as $label) {
            $labels .= ':'.CypherHelper::escapeIdentifier($label);
        }

        return sprintf('UNWIND $rows AS row CREATE (node%s) SET node = row', $labels);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rowsByStatement
     */
    private function writeRows(array $rowsByStatement): void
    {
        foreach ($rowsByStatement as $statement => $rows) {
            $this->cypherEntityManager->getClient()->writeTransaction(
                static function (TransactionInterface $transaction) use ($statement, $rows): void {
                    $transaction->runStatement(Statement::create($statement, ['rows' => $rows]));
                }
            );
        }
    }

    /**
     * Start and end nodes are looked up first and addressed by their internal ids, so that one statement per relation
     * type is enough: with their labels in the statement, Neo4j would have to plan one for every combination of the
     * relation type and both labels.
     *
     * @param list<RelationInterface> $relations
     *
     * @return array<string, list<array<string, mixed>>> by statement
     */
    private function getRelationRows(array $relations): array
    {
        /** @var array<string, array<string, true>> $idsByLabel */
        $idsByLabel = [];
        foreach ($relations as $relation) {
            foreach ([$relation->getStartNode(), $relation->getEndNode()] as $node) {
                /** @psalm-suppress MixedAssignment */
                $id = $node?->getIdentifiers()['id'] ?? null;
                foreach ($node?->getLabels() ?? [] as $label) {
                    if (is_string($id)) {
                        $idsByLabel[$label][$id] = true;
                    }
                }
            }
        }
        $internalIds = [];
        foreach ($idsByLabel as $label => $ids) {
            $internalIds += $this->elementIdPageService->getInternalNodeIds($label, array_keys($ids));
        }

        $rows = [];
        foreach ($relations as $relation) {
            $type = $relation->getType();
            $startId = $relation->getStartNode()?->getIdentifiers()['id'] ?? null;
            $endId = $relation->getEndNode()?->getIdentifiers()['id'] ?? null;
            if (null === $type || !is_string($startId) || !is_string($endId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Relation requires a type, a start and an end node.'); // @codeCoverageIgnore
            }
            if (!isset($internalIds[$startId], $internalIds[$endId])) {
                continue;
            }
            $statement = sprintf(
                'UNWIND $rows AS row MATCH (startNode) WHERE elementId(startNode) = row.start '.
                'MATCH (endNode) WHERE elementId(endNode) = row.end '.
                'CREATE (startNode)-[relation:%s]->(endNode) SET relation = row.properties',
                CypherHelper::escapeIdentifier($type)
            );
            $rows[$statement][] = [
                'start' => $internalIds[$startId],
                'end' => $internalIds[$endId],
                'properties' => $relation->getProperties(),
            ];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $body
     */
    private function sendBulk(array $body): void
    {
        if ([] === $body) {
            return;
        }
        /** @psalm-suppress InvalidArgument */
        $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->bulk(['body' => $body]);
        if (!($response instanceof Elasticsearch)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected Elasticsearch response, not %s.', get_debug_type($response))); // @codeCoverageIgnore
        }
        $result = $response->asArray();
        if (false === ($result['errors'] ?? false)) {
            return;
        }
        /** @psalm-suppress MixedAssignment */
        $items = is_array($result['items'] ?? null) ? $result['items'] : [];
        /** @psalm-suppress MixedAssignment */
        foreach ($items as $item) {
            /** @psalm-suppress MixedAssignment */
            $action = is_array($item) ? current($item) : null;
            if (is_array($action) && isset($action['error'])) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Unable to write search documents: %s', \Safe\json_encode($action['error'])));
            }
        }
    }
}
