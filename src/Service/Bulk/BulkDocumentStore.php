<?php

declare(strict_types=1);

namespace App\Service\Bulk;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherRowHelper;
use App\Helper\ElasticsearchClientHelper;
use App\Type\FragmentGroup;
use Elastic\Elasticsearch\Response\Elasticsearch;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\WriteError;
use Psr\Log\LoggerInterface;
use Syndesi\ElasticDataStructures\Contract\DocumentInterface as ElasticDocumentInterface;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;
use Throwable;

/**
 * Writes the document and search parts of bulk writes, after the graph was written. Neither database is part of the graph
 * transaction, so a failure is reported per element. Writes follow the entity managers, which write one element each.
 */
class BulkDocumentStore
{
    public function __construct(
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private LoggerInterface $logger,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @param list<FragmentGroup> $fragmentGroups
     *
     * @return array<string, true> ids of the elements whose document could not be written
     */
    public function insert(array $fragmentGroups): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $operations */
        $operations = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $fragment = $fragmentGroup->getMongoFragment();
            // a property which is null is not stored
            $operations[CypherRowHelper::requireString($fragment->getCollection())][CypherRowHelper::requireString($fragment->getIdentifier())] = [
                'insertOne' => [array_filter($fragment->getProperties(), static fn (mixed $value): bool => null !== $value)],
            ];
        }

        return $this->writeMongo($operations);
    }

    /**
     * @param list<FragmentGroup> $fragmentGroups
     *
     * @return array<string, true>
     */
    public function merge(array $fragmentGroups): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $operations */
        $operations = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $fragment = $fragmentGroup->getMongoFragment();
            $identifier = CypherRowHelper::requireString($fragment->getIdentifier());
            $properties = $fragment->getProperties();
            unset($properties['_id']);
            $set = array_filter($properties, static fn (mixed $value): bool => null !== $value);
            $update = [] === $set ? [] : ['$set' => $set];
            $unset = array_diff_key($properties, $set);
            if ([] !== $unset) {
                $update['$unset'] = array_fill_keys(array_keys($unset), '');
            }
            if ([] !== $update) {
                $operations[CypherRowHelper::requireString($fragment->getCollection())][$identifier] = ['updateOne' => [['_id' => $identifier], $update, ['upsert' => true]]];
            }
        }

        return $this->writeMongo($operations);
    }

    /**
     * @param list<FragmentGroup> $fragmentGroups
     *
     * @return array<string, true>
     */
    public function delete(array $fragmentGroups): array
    {
        /** @var array<string, array<string, array<string, mixed>>> $operations */
        $operations = [];
        foreach ($fragmentGroups as $fragmentGroup) {
            $fragment = $fragmentGroup->getMongoFragment();
            $identifier = CypherRowHelper::requireString($fragment->getIdentifier());
            $operations[CypherRowHelper::requireString($fragment->getCollection())][$identifier] = ['deleteOne' => [['_id' => $identifier]]];
        }

        return $this->writeMongo($operations);
    }

    /**
     * @param list<ElasticDocumentInterface> $documents
     *
     * @return array<string, true>
     */
    public function createSearchDocuments(array $documents): array
    {
        $body = [];
        foreach ($documents as $document) {
            $properties = $document->getProperties();
            unset($properties['_id']);
            $body[] = ['index' => $this->getAddress($document)];
            $body[] = (object) array_filter($properties, static fn (mixed $value): bool => null !== $value);
        }

        return $this->sendElasticBulk($body);
    }

    /**
     * Sets the properties of the documents, creating missing ones; a property which is null is removed.
     *
     * @param list<ElasticDocumentInterface> $documents
     *
     * @return array<string, true>
     */
    public function mergeSearchDocuments(array $documents): array
    {
        $body = [];
        foreach ($documents as $document) {
            $properties = $document->getProperties();
            unset($properties['_id']);
            $set = array_filter($properties, static fn (mixed $value): bool => null !== $value);
            $body[] = ['update' => $this->getAddress($document)];
            $body[] = ['doc' => (object) $set, 'doc_as_upsert' => true];
            $removed = array_keys(array_diff_key($properties, $set));
            if ([] !== $removed) {
                // partial document updates can only set a field to null, removing it takes a script
                $body[] = ['update' => $this->getAddress($document)];
                $body[] = ['script' => [
                    'lang' => 'painless',
                    'source' => 'boolean changed = false; for (def field : params.fields) { if (ctx._source.containsKey(field)) { ctx._source.remove(field); changed = true; } } if (!changed) { ctx.op = "none"; }',
                    'params' => ['fields' => $removed],
                ]];
            }
        }

        return $this->sendElasticBulk($body);
    }

    /**
     * Deleting a missing document is not an error.
     *
     * @param list<ElasticDocumentInterface> $documents
     *
     * @return array<string, true>
     */
    public function deleteSearchDocuments(array $documents): array
    {
        return $this->sendElasticBulk(array_map(fn (ElasticDocumentInterface $document): array => ['delete' => $this->getAddress($document)], $documents));
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $operations by collection and id
     *
     * @return array<string, true>
     */
    private function writeMongo(array $operations): array
    {
        $failed = [];
        foreach ($operations as $collection => $byId) {
            $ids = array_keys($byId);
            try {
                /** @psalm-suppress ArgumentTypeCoercion */
                // @phpstan-ignore argument.type
                $this->getCollection($collection)->bulkWrite(array_values($byId), ['ordered' => false]);
            } catch (BulkWriteException $exception) {
                $this->logger->error('Unable to write documents of a bulk request.', ['exception' => $exception]);
                /** @var list<WriteError> $errors */
                $errors = $exception->getWriteResult()->getWriteErrors();
                foreach ($errors as $error) {
                    $failed[$ids[$error->getIndex()]] = true;
                }
            } catch (Throwable $exception) {
                // e.g. a single document which is too big is refused by the driver before anything is sent
                $this->logger->error('Unable to write documents of a bulk request, writing them one by one.', ['exception' => $exception]);
                foreach ($byId as $id => $operation) {
                    try {
                        /** @psalm-suppress ArgumentTypeCoercion */
                        // @phpstan-ignore argument.type
                        $this->getCollection($collection)->bulkWrite([$operation]);
                    } catch (Throwable $singleException) {
                        $this->logger->error(sprintf("Unable to write the document of element '%s'.", $id), ['exception' => $singleException]);
                        $failed[$id] = true;
                    }
                }
            }
        }

        return $failed;
    }

    private function getCollection(string $collection): Collection
    {
        return $this->mongoEntityManager->getClient()
            ->selectDatabase((string) $this->mongoEntityManager->getDatabase())
            ->selectCollection($collection);
    }

    /**
     * @return array{_index: string, _id: string}
     */
    private function getAddress(ElasticDocumentInterface $document): array
    {
        return ['_index' => (string) $document->getIndex(), '_id' => CypherRowHelper::requireString($document->getIdentifier())];
    }

    /**
     * @param list<mixed> $body
     *
     * @return array<string, true>
     */
    private function sendElasticBulk(array $body): array
    {
        if ([] === $body) {
            return [];
        }
        /** @psalm-suppress InvalidArgument */
        $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->bulk(['body' => $body]);
        if (!($response instanceof Elasticsearch)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected Elasticsearch response, not %s.', get_debug_type($response))); // @codeCoverageIgnore
        }
        $result = $response->asArray();
        if (false === ($result['errors'] ?? false)) {
            return [];
        }
        $failed = [];
        /** @var list<array<string, array{_id: string, error?: mixed}>> $items */
        $items = $result['items'] ?? [];
        foreach ($items as $item) {
            $action = current($item);
            if (false !== $action && isset($action['error'])) {
                $this->logger->error('Unable to write a search document of a bulk request.', ['elementId' => $action['_id'], 'error' => $action['error']]);
                $failed[$action['_id']] = true;
            }
        }

        return $failed;
    }
}
