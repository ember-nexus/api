<?php

declare(strict_types=1);

namespace App\Service\Schema\Backend;

use App\Contract\SchemaBackendInterface;
use App\Helper\MixedHelper;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\Neo4jMigrationPlanner;
use App\Service\Schema\ServerVersionService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use Laudis\Neo4j\Databags\Statement;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

#[AsTaggedItem(priority: 30)]
class Neo4jSchemaBackend implements SchemaBackendInterface
{
    /** shorter than the TTL of the migration lock, which is refreshed after every step */
    public const int AWAIT_INDEX_TIMEOUT_IN_SECONDS = 600;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private Neo4jMigrationPlanner $neo4jMigrationPlanner,
        private ServerVersionService $serverVersionService,
        private StorageLayoutService $storageLayoutService,
    ) {
    }

    public function getTarget(): string
    {
        return Neo4jMigrationPlanner::TARGET;
    }

    public function plan(SchemaDefinition $schema): array
    {
        return $this->neo4jMigrationPlanner->plan($schema, $this->getExistingIndices($schema->getName()), $this->serverVersionService->getNeo4jVersion(), $this->storageLayoutService->getLayout($schema->getName()));
    }

    public function isAdditive(array $step): bool
    {
        // index builds on existing data can take long, Neo4j is always migrated
        return false;
    }

    public function execute(array $step): void
    {
        if (Neo4jMigrationPlanner::ACTION_UNSUPPORTED_INDEX === ($step['action'] ?? null)) {
            throw new RuntimeException(MixedHelper::toString($step['description'] ?? 'The index is not supported.'));
        }
        $client = $this->cypherEntityManager->getClient();
        $client->runStatement(Statement::create(MixedHelper::toString($step['statement'])));
        if (Neo4jMigrationPlanner::ACTION_CREATE_INDEX === ($step['action'] ?? null)) {
            $this->awaitIndex(MixedHelper::toString($step['name'] ?? ''));
        }
    }

    /**
     * `CREATE INDEX` returns before the index is populated. The step only succeeds once the index is online, a failed
     * population fails the step with the reason of Neo4j.
     *
     * @throws RuntimeException
     */
    private function awaitIndex(string $name): void
    {
        $client = $this->cypherEntityManager->getClient();
        try {
            $client->runStatement(Statement::create('CALL db.awaitIndex($name, $seconds)', ['name' => $name, 'seconds' => self::AWAIT_INDEX_TIMEOUT_IN_SECONDS]));
        } catch (Throwable $throwable) {
            $result = $client->runStatement(Statement::create('SHOW INDEXES YIELD name, state, populationPercent WHERE name = $name RETURN state, populationPercent', ['name' => $name]));
            $row = $result->count() > 0 ? $result->first() : null;
            $state = null === $row ? 'missing' : MixedHelper::toString($row->get('state'));
            throw new RuntimeException(sprintf("The index '%s' is not online (state %s): %s", $name, $state, $throwable->getMessage()), 0, $throwable);
        }
    }

    public function findSchemaProblems(SchemaDefinition $schema): array
    {
        return [];
    }

    public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
    {
        $type = '`'.str_replace('`', '``', $schema->getName()).'`';
        $pattern = ElementKind::RELATION === $schema->getKind() ? sprintf('()-[e:%s]->()', $type) : sprintf('(e:%s)', $type);
        $condition = null === $property ? '' : sprintf(' WHERE e.`%s` IS NOT NULL', str_replace('`', '``', $property));

        return $this->cypherEntityManager->getClient()->runStatement(Statement::create(sprintf('MATCH %s%s RETURN 1 AS found LIMIT 1', $pattern, $condition)))->count() > 0;
    }

    /**
     * @return list<array{name: string, labelsOrTypes: list<string>, type: string, properties?: list<string>, state?: string}>
     */
    private function getExistingIndices(string $type): array
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'SHOW INDEXES YIELD name, labelsOrTypes, type, properties, state WHERE name STARTS WITH $prefix AND $type IN labelsOrTypes RETURN name, labelsOrTypes, type, properties, state',
            ['prefix' => Neo4jMigrationPlanner::INDEX_PREFIX, 'type' => $type]
        ));
        $indices = [];
        foreach ($result as $row) {
            $labelsOrTypes = $row->get('labelsOrTypes');
            $index = [
                'name' => MixedHelper::toString($row->get('name')),
                'labelsOrTypes' => array_values(array_map(static fn (mixed $label): string => MixedHelper::toString($label), is_iterable($labelsOrTypes) ? [...$labelsOrTypes] : [])),
                'type' => MixedHelper::toString($row->get('type')),
            ];
            $state = $row->hasKey('state') ? $row->get('state') : null;
            if (is_string($state)) {
                $index['state'] = $state;
            }
            $properties = $row->hasKey('properties') ? $row->get('properties') : null;
            if (is_iterable($properties)) {
                $index['properties'] = array_values(array_map(static fn (mixed $property): string => MixedHelper::toString($property), [...$properties]));
            }
            $indices[] = $index;
        }

        return $indices;
    }
}
