<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\ElasticsearchClientHelper;
use App\Helper\MixedHelper;
use Elastic\Elasticsearch\Response\Elasticsearch;
use MongoDB\Model\CollectionInfo;
use RuntimeException;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * Reads the state of Elasticsearch and MongoDB which {@see ElasticsearchMigrationPlanner} and
 * {@see MongoMigrationPlanner} plan against, and executes their steps.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArrayAccess
 */
class SecondaryDatabaseMigrationService
{
    public function __construct(
        private ElasticEntityManager $elasticEntityManager,
        private MongoEntityManager $mongoEntityManager,
    ) {
    }

    /**
     * @return array<string, mixed>|null the `properties` of the mapping of the index, null if the index does not exist
     */
    public function getElasticsearchProperties(string $index): ?array
    {
        $indices = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->indices();
        if (!$this->indexExists($index)) {
            return null;
        }
        $response = $indices->getMapping(['index' => $index]);
        if (!($response instanceof Elasticsearch)) {
            throw new RuntimeException('Elasticsearch did not answer synchronously.');
        }
        $mapping = $response->asArray();
        $properties = is_array($mapping[$index] ?? null) && is_array($mapping[$index]['mappings'] ?? null) ? ($mapping[$index]['mappings']['properties'] ?? []) : [];

        /** @var array<string, mixed> $result */
        $result = is_array($properties) ? $properties : [];

        return $result;
    }

    private function indexExists(string $index): bool
    {
        $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->indices()->exists(['index' => $index]);

        return $response instanceof Elasticsearch && $response->asBool();
    }

    /**
     * @return array{validator: array<string, mixed>|null}|null null if the collection does not exist
     */
    public function getMongoCollection(string $collection): ?array
    {
        $database = $this->mongoEntityManager->getClient()->selectDatabase((string) $this->mongoEntityManager->getDatabase());
        /** @var CollectionInfo $info */
        foreach ($database->listCollections(['filter' => ['name' => $collection]]) as $info) {
            $options = $info->getOptions();
            $validator = $options['validator'] ?? null;
            $decoded = null === $validator ? null : json_decode(json_encode($validator, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed>|null $result */
            $result = is_array($decoded) ? $decoded : null;

            return ['validator' => $result];
        }

        return null;
    }

    /**
     * Executes a step of {@see ElasticsearchMigrationPlanner} or {@see MongoMigrationPlanner}.
     *
     * @param array<string, mixed> $step
     *
     * @throws RuntimeException if the step fails
     */
    public function execute(array $step): void
    {
        $request = json_decode(MixedHelper::toString($step['statement']), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($request)) {
            throw new RuntimeException('The statement of the step is not valid.');
        }
        match ($step['target'] ?? null) {
            ElasticsearchMigrationPlanner::TARGET => $this->executeElasticsearch($request),
            MongoMigrationPlanner::TARGET => $this->executeMongo($request),
            default => throw new RuntimeException(sprintf("Unknown target '%s'.", MixedHelper::toString($step['target'] ?? ''))),
        };
    }

    /**
     * @param array<array-key, mixed> $request
     */
    private function executeElasticsearch(array $request): void
    {
        if ('NONE' === ($request['method'] ?? null)) {
            throw new RuntimeException(MixedHelper::toString($request['reason'] ?? 'The mapping is incompatible.'));
        }
        $indices = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->indices();
        $index = MixedHelper::toString($request['index']);
        $properties = $request['properties'] ?? [];
        if ([] === $properties) {
            throw new RuntimeException('The step does not contain a mapping.');
        }
        if (!$this->indexExists($index)) {
            $indices->create(['index' => $index, 'body' => ['mappings' => ['properties' => $properties]]]);

            return;
        }
        $indices->putMapping(['index' => $index, 'body' => ['properties' => $properties]]);
    }

    /**
     * @param array<array-key, mixed> $request
     */
    private function executeMongo(array $request): void
    {
        $database = $this->mongoEntityManager->getClient()->selectDatabase((string) $this->mongoEntityManager->getDatabase());
        $collection = MixedHelper::toString($request['collection']);
        $validator = $request['validator'] ?? null;
        $options = ['validationLevel' => 'moderate', 'validationAction' => 'error'];
        switch ($request['operation'] ?? null) {
            case 'create':
                $database->createCollection($collection, ['validator' => $validator, ...$options]);
                break;
            case 'update':
                $database->command(['collMod' => $collection, 'validator' => $validator, ...$options]);
                break;
            case 'remove':
                $database->command(['collMod' => $collection, 'validator' => (object) []]);
                break;
            default:
                throw new RuntimeException('Unknown MongoDB operation.');
        }
    }
}
