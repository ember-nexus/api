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
use MongoDB\Driver\Exception\ConnectionException;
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
    private const int DUPLICATE_KEY = 11000;
    // the client builds one string of the whole request, so big documents have to be sent in several ones
    private const int SEARCH_REQUEST_BYTES = 8_388_608;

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
                if ([] === $errors) {
                    // e.g. a write concern error: which documents are safe is unknown
                    $failed += array_fill_keys($ids, true);
                }
            } catch (ConnectionException $exception) {
                // writing them one by one would only wait for the same timeout once per document
                $this->logger->error('Unable to write documents of a bulk request.', ['exception' => $exception]);
                $failed += array_fill_keys($ids, true);
            } catch (Throwable $exception) {
                // e.g. a single document which is too big is refused by the driver before anything is sent
                $this->logger->error('Unable to write documents of a bulk request, writing them one by one.', ['exception' => $exception]);
                foreach ($byId as $id => $operation) {
                    try {
                        /** @psalm-suppress ArgumentTypeCoercion */
                        // @phpstan-ignore argument.type
                        $this->getCollection($collection)->bulkWrite([$operation]);
                    } catch (Throwable $singleException) {
                        if ($this->wasInsertedBefore($operation, $singleException)) {
                            continue;
                        }
                        $this->logger->error(sprintf("Unable to write the document of element '%s'.", $id), ['exception' => $singleException]);
                        $failed[$id] = true;
                    }
                }
            }
        }

        return $failed;
    }

    /**
     * The failed bulk write may have inserted the document already.
     *
     * @param array<string, mixed> $operation
     */
    private function wasInsertedBefore(array $operation, Throwable $exception): bool
    {
        if (!isset($operation['insertOne']) || !($exception instanceof BulkWriteException)) {
            return false;
        }
        /** @var list<WriteError> $errors */
        $errors = $exception->getWriteResult()->getWriteErrors();

        return [] !== $errors && self::DUPLICATE_KEY === $errors[0]->getCode();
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
        $failed = [];
        $request = [];
        $bytes = 0;
        /** @psalm-suppress MixedAssignment */
        foreach ($body as $entry) {
            // a request may only end in front of an action, its document has to follow it
            if ($bytes >= self::SEARCH_REQUEST_BYTES && $this->isAction($entry)) {
                $failed += $this->sendElasticRequest($request);
                $request = [];
                $bytes = 0;
            }
            /** @psalm-suppress MixedAssignment */
            $request[] = $entry;
            $bytes += strlen(\Safe\json_encode($entry, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        if ([] !== $request) {
            $failed += $this->sendElasticRequest($request);
        }

        return $failed;
    }

    private function isAction(mixed $entry): bool
    {
        return is_array($entry) && [] !== array_intersect_key($entry, ['index' => true, 'update' => true, 'delete' => true]);
    }

    /**
     * @param list<mixed> $body
     *
     * @return array<string, true>
     */
    private function sendElasticRequest(array $body): array
    {
        try {
            /** @psalm-suppress InvalidArgument */
            $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->bulk(['body' => $body]);
            if (!($response instanceof Elasticsearch)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected Elasticsearch response, not %s.', get_debug_type($response))); // @codeCoverageIgnore
            }
            $result = $response->asArray();
        } catch (Throwable $exception) {
            // the graph is written already, so the caller has to finish its work: report instead of throwing
            $this->logger->error('Unable to write search documents of a bulk request.', ['exception' => $exception]);

            return $this->getIdsOfBody($body);
        }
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

    /**
     * @param list<mixed> $body
     *
     * @return array<string, true> ids of all elements which the body writes
     */
    private function getIdsOfBody(array $body): array
    {
        $ids = [];
        foreach ($body as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach (['index', 'update', 'delete'] as $action) {
                if (isset($entry[$action]) && is_array($entry[$action]) && is_string($entry[$action]['_id'] ?? null)) {
                    $ids[$entry[$action]['_id']] = true;
                }
            }
        }

        return $ids;
    }
}
