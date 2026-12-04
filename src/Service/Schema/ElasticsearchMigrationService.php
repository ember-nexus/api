<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\ElasticsearchClientHelper;
use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use Elastic\Elasticsearch\Response\Elasticsearch;
use RuntimeException;
use stdClass;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

/**
 * Reads the state of Elasticsearch which {@see ElasticsearchMigrationPlanner} plans against, and executes its steps.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArrayAccess
 */
class ElasticsearchMigrationService
{
    public function __construct(
        private ElasticEntityManager $elasticEntityManager,
    ) {
    }

    /**
     * @return array<string, mixed>|null the `properties` of the mapping of the index, null if the index does not exist
     */
    public function getElasticsearchProperties(string $index): ?array
    {
        $mappings = $this->getElasticsearchMappings($index);
        if (null === $mappings) {
            return null;
        }
        $properties = $mappings['properties'] ?? [];

        /** @var array<string, mixed> $result */
        $result = is_array($properties) ? $properties : [];

        return $result;
    }

    /**
     * @return list<array<string, mixed>> the `dynamic_templates` of the mapping of the index, empty if there are none or the index does not exist
     */
    public function getElasticsearchDynamicTemplates(string $index): array
    {
        $templates = $this->getElasticsearchMappings($index)['dynamic_templates'] ?? [];

        /** @var list<array<string, mixed>> $result */
        $result = is_array($templates) ? array_values($templates) : [];

        return $result;
    }

    /**
     * @return array<string, mixed>|null the mapping of the index, null if the index does not exist
     */
    private function getElasticsearchMappings(string $index): ?array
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
        $mappings = is_array($mapping[$index] ?? null) && is_array($mapping[$index]['mappings'] ?? null) ? $mapping[$index]['mappings'] : [];

        /** @var array<string, mixed> $mappings */
        return $mappings;
    }

    private function indexExists(string $index): bool
    {
        $response = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->indices()->exists(['index' => $index]);

        return $response instanceof Elasticsearch && $response->asBool();
    }

    /**
     * Executes a step of {@see ElasticsearchMigrationPlanner}.
     *
     * @param array<string, mixed> $step
     *
     * @throws RuntimeException if the step fails
     */
    public function execute(array $step): void
    {
        $request = $step['statement'] ?? null;
        if (is_string($request)) {
            // steps which were stored before statements became JSON objects
            $request = JsonObjectHelper::decode($request, 0);
        }
        if ($request instanceof stdClass) {
            $request = get_object_vars($request);
        }
        if (!is_array($request) || [] === $request) {
            throw new RuntimeException('The step has no statement, generate a new migration.');
        }
        $this->executeRequest($request);
    }

    /**
     * @param array<array-key, mixed> $request
     */
    private function executeRequest(array $request): void
    {
        if ('NONE' === ($request['method'] ?? null)) {
            throw new RuntimeException(MixedHelper::toString($request['reason'] ?? 'The mapping is incompatible.'));
        }
        $indices = ElasticsearchClientHelper::requireClient($this->elasticEntityManager->getClient())->indices();
        $index = MixedHelper::toString($request['index']);
        $properties = $request['properties'] ?? [];
        $templates = $request['dynamic_templates'] ?? null;
        if ([] === $properties && null === $templates) {
            throw new RuntimeException('The step does not contain a mapping.');
        }
        $body = [];
        if ([] !== $properties) {
            $body['properties'] = $properties;
        }
        if (null !== $templates) {
            $body['dynamic_templates'] = $templates;
        }
        if (!$this->indexExists($index)) {
            // Elasticsearch is a secondary database: a value which does not fit the mapping (e.g. after a type change of
            // the schema, or a geometry which Elasticsearch considers invalid) is left out of the index instead of failing
            // the write, which the primary databases already accepted
            $indices->create(['index' => $index, 'body' => ['settings' => ['index.mapping.ignore_malformed' => true], 'mappings' => $body]]);

            return;
        }
        $indices->putMapping(['index' => $index, 'body' => $body]);
    }
}
