<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Service\ElementFragmentizeService;
use Elastic\Elasticsearch\Client as ElasticClient;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * Writes the property `_renditions` of an element, and nothing else.
 *
 * Writing the whole element instead would revert changes which other requests made since it was read, and merging would
 * recreate an element which was deleted meanwhile. All three statements therefore only update what exists. The other
 * way round, `ElementManager` never writes `_renditions` when it merges an element.
 */
class RenditionMetadataStore
{
    public function __construct(
        private ElementFragmentizeService $elementFragmentizeService,
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $metadata by rendition name, empty removes the property
     */
    public function write(NodeElementInterface|RelationElementInterface $element, array $metadata): void
    {
        $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
        $id = (string) $element->getId()?->toString();
        $collection = (string) $fragmentGroup->getMongoFragment()->getCollection();
        $label = str_replace('`', '``', $collection);
        $match = $element instanceof NodeElementInterface ? sprintf('MATCH (e:`%s` {id: $id})', $label) : sprintf('MATCH ()-[e:`%s` {id: $id}]->()', $label);

        // Neo4j only holds a placeholder, and decides whether the element still exists
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            $match.' SET e.'.RenditionService::PROPERTY.' = $placeholder RETURN e.id AS id',
            ['id' => $id, 'placeholder' => [] === $metadata ? null : true]
        ));
        if (0 === $result->count()) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $this->mongoEntityManager->getClient()
            ->selectDatabase((string) $this->mongoEntityManager->getDatabase())
            ->selectCollection($collection)
            ->updateOne(
                ['_id' => $id],
                [] === $metadata ? ['$unset' => [RenditionService::PROPERTY => '']] : ['$set' => [RenditionService::PROPERTY => $metadata]]
            );

        $this->writeSearchDocument((string) $fragmentGroup->getElasticFragment()->getIndex(), $id, $metadata);
    }

    /**
     * A partial document update merges objects, which would keep the entries of deleted renditions: the script replaces
     * the field as a whole.
     *
     * @param array<string, array<string, mixed>> $metadata
     */
    private function writeSearchDocument(string $index, string $id, array $metadata): void
    {
        /** @var ElasticClient $client */
        $client = $this->elasticEntityManager->getClient();
        try {
            $client->update([
                'index' => $index,
                'id' => $id,
                'retry_on_conflict' => 3,
                'body' => [
                    'script' => [
                        'lang' => 'painless',
                        'source' => sprintf('if (params.value == null) { ctx._source.remove(\'%1$s\') } else { ctx._source[\'%1$s\'] = params.value }', RenditionService::PROPERTY),
                        'params' => ['value' => [] === $metadata ? null : $metadata],
                    ],
                ],
            ]);
        } catch (ClientResponseException $exception) {
            // no search document, e.g. it is rebuilt by another process; nothing to update
            if (404 !== $exception->getCode()) {
                throw $exception;
            }
        }
    }
}
