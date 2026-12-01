<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\CypherHelper;
use App\Helper\SchemaIndexHelper;
use App\Helper\SchemaIndexNameHelper;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\StorageLayout;

/**
 * Calculates which changes of the primary database (Neo4j) the schema of a type needs: the property indices which the
 * top-level properties of the schema ask for with their `index` setting. Properties without it are not indexed.
 *
 * - the intent `exact` creates a range index.
 * - the intent `fulltext` creates a full-text index, see {@see Neo4jIndexGenerator::getStrategies()}.
 * - the setting `neo4j` of a property creates a raw index of the property, `{type: range|text|point|fulltext, options?}`.
 * - the raw indices of the schema, `indices.neo4j`, can cover several properties.
 *
 * The plan is calculated from the schema and the indices which exist, it does not depend on earlier versions of the
 * schema. Indices which are managed by the schemas have the prefix {@see self::INDEX_PREFIX}, all other indices are
 * never touched.
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 * @psalm-suppress PossiblyInvalidOperand
 */
class Neo4jMigrationPlanner
{
    public function __construct(
        private Neo4jIndexGenerator $neo4jIndexGenerator = new Neo4jIndexGenerator(),
    ) {
    }

    public const string INDEX_PREFIX = SchemaIndexNameHelper::PREFIX;

    public const string TARGET = 'neo4j';
    public const string ACTION_CREATE_INDEX = 'create-index';
    public const string ACTION_DROP_INDEX = 'drop-index';
    public const string ACTION_UNSUPPORTED_INDEX = 'unsupported-index';

    /**
     * @param list<array{name: string, labelsOrTypes: list<string>, type?: string, properties?: list<string>, state?: string}> $existingIndices the indices of the database, `type` is e.g. `RANGE`, `state` e.g. `ONLINE`
     * @param string|null                                                                                                      $serverVersion   the version of Neo4j, null if it is not known
     * @param StorageLayout|null                                                                                               $layout          where the properties are stored, the defaults of the schema if not given
     *
     * @return list<array{target: string, action: string, name: string, description: string, statement: string, blocking?: bool}>
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function plan(SchemaDefinition $schema, array $existingIndices, ?string $serverVersion = null, ?StorageLayout $layout = null): array
    {
        [$desired, $unsupported] = $this->getDesiredIndices($schema, $serverVersion, $layout ?? new StorageLayout($schema->getProperties()));

        $existing = [];
        foreach ($existingIndices as $index) {
            if (str_starts_with($index['name'], self::INDEX_PREFIX) && $index['labelsOrTypes'] === [$schema->getName()]) {
                $existing[$index['name']] = $index;
            }
        }

        $steps = [];
        foreach ($existing as $name => $index) {
            if (!array_key_exists($name, $desired)) {
                $steps[] = $this->dropStep($name, sprintf("Drop the index '%s', it is not part of the schema anymore.", $name));
                continue;
            }
            if ('FAILED' === ($index['state'] ?? null)) {
                // a failed index is never used, it has to be built again
                unset($existing[$name]);
                $steps[] = $this->dropStep($name, sprintf("Drop the index '%s', it is in the state FAILED and is created again.", $name));
                continue;
            }
            $existingType = $index['type'] ?? null;
            if (null !== $existingType && $existingType !== $desired[$name]['type']) {
                unset($existing[$name]);
                $steps[] = $this->dropStep($name, sprintf("Drop the index '%s', it is a %s index and the schema needs a %s index.", $name, strtolower($existingType), strtolower($desired[$name]['type'])));
                continue;
            }
            if (array_key_exists('properties', $index) && $index['properties'] !== $desired[$name]['properties']) {
                unset($existing[$name]);
                $steps[] = $this->dropStep($name, sprintf("Drop the index '%s', it covers other properties than the schema defines.", $name));
            }
        }
        foreach ($desired as $name => $index) {
            if (array_key_exists($name, $existing)) {
                continue;
            }
            $steps[] = [
                'target' => self::TARGET,
                'action' => self::ACTION_CREATE_INDEX,
                'name' => $name,
                'description' => $index['description'],
                'statement' => $this->buildCreateStatement($schema, $name, $index['type'], $index['properties'], $index['options']),
            ];
        }

        // unsupported indices fail the migration before Neo4j is changed, like the incompatible Elasticsearch fields
        $unsupportedSteps = [];
        foreach ($unsupported as $name => [$propertyName, $intent]) {
            $unsupportedSteps[] = [
                'target' => self::TARGET,
                'action' => self::ACTION_UNSUPPORTED_INDEX,
                'name' => $name,
                'description' => sprintf("Neo4j %s does not provide an index for the intent '%s' of the property '%s'. The step fails, define another intent or update Neo4j.", $serverVersion ?? '', $intent->value, $propertyName),
                'statement' => '',
                'blocking' => true,
            ];
        }

        return [...$unsupportedSteps, ...$steps];
    }

    /**
     * The indices which the schema needs: one per index intent of a property, the raw index of a property (`neo4j`), and
     * the raw indices of the schema (`indices.neo4j`).
     *
     * @return array{array<string, array{type: string, properties: list<string>, options: array<array-key, mixed>|null, description: string}>, array<string, array{string, SchemaIndexIntent}>}
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     * @psalm-suppress MixedReturnTypeCoercion
     */
    private function getDesiredIndices(SchemaDefinition $schema, ?string $serverVersion, StorageLayout $layout): array
    {
        $desired = [];
        $unsupported = [];
        foreach ($schema->getProperties() as $propertyName => $definition) {
            $propertyName = (string) $propertyName;
            foreach (SchemaIndexHelper::resolve($definition, self::TARGET, $layout->getPlacement($propertyName, null)->storage) as $intent) {
                $name = $this->getIndexName($schema, $propertyName, $intent);
                $strategy = $this->neo4jIndexGenerator->selectStrategy($intent, $serverVersion);
                if (null === $strategy) {
                    $unsupported[$name] = [$propertyName, $intent];
                    continue;
                }
                $desired[$name] = ['type' => $strategy->indexType, 'properties' => [$propertyName], 'options' => null, 'description' => sprintf("Create a %s index on property '%s'.", strtolower($strategy->indexType), $propertyName)];
            }
            $raw = $definition['neo4j'] ?? null;
            if (is_array($raw) && is_string($raw['type'] ?? null)) {
                $options = is_array($raw['options'] ?? null) ? $raw['options'] : null;
                $desired[$this->getRawIndexName($schema, $propertyName, $options)] = [
                    'type' => strtoupper($raw['type']),
                    'properties' => [$propertyName],
                    'options' => $options,
                    'description' => sprintf("Create the raw %s index of the property '%s'.", $raw['type'], $propertyName),
                ];
            }
        }
        $rawIndices = $schema->getIndices()[self::TARGET] ?? [];
        foreach (is_array($rawIndices) ? $rawIndices : [] as $raw) {
            if (!is_array($raw) || !is_string($raw['name'] ?? null) || !is_string($raw['type'] ?? null) || !is_array($raw['properties'] ?? null)) {
                continue;
            }
            /** @var list<string> $properties */
            $properties = array_values($raw['properties']);
            $options = is_array($raw['options'] ?? null) ? $raw['options'] : null;
            $desired[$this->getCompositeIndexName($schema, $raw['name'], $options)] = [
                'type' => strtoupper($raw['type']),
                'properties' => $properties,
                'options' => $options,
                'description' => sprintf("Create the raw %s index '%s' on the properties %s.", $raw['type'], $raw['name'], implode(', ', array_map(static fn (string $property): string => "'".$property."'", $properties))),
            ];
        }

        return [$desired, $unsupported];
    }

    /**
     * @param list<string>                 $properties
     * @param array<array-key, mixed>|null $options
     */
    private function buildCreateStatement(SchemaDefinition $schema, string $name, string $type, array $properties, ?array $options): string
    {
        $pattern = ElementKind::NODE === $schema->getKind()
            ? sprintf('(e:%s)', CypherHelper::escapeIdentifier($schema->getName()))
            : sprintf('()-[e:%s]-()', CypherHelper::escapeIdentifier($schema->getName()));
        $accessors = implode(', ', array_map(fn (string $property): string => 'e.'.CypherHelper::escapeIdentifier($property), $properties));
        $statement = 'FULLTEXT' === $type
            ? sprintf('CREATE FULLTEXT INDEX %s IF NOT EXISTS FOR %s ON EACH [%s]', CypherHelper::escapeIdentifier($name), $pattern, $accessors)
            : sprintf('CREATE %s INDEX %s IF NOT EXISTS FOR %s ON (%s)', $type, CypherHelper::escapeIdentifier($name), $pattern, $accessors);
        if (null !== $options && [] !== $options) {
            $statement .= ' OPTIONS '.$this->toCypherLiteral($options);
        }

        return $statement;
    }

    /**
     * Cypher literals of the options of an index, which only consist of maps, lists, strings, numbers and booleans.
     */
    private function toCypherLiteral(mixed $value): string
    {
        if (is_array($value) && !array_is_list($value)) {
            $entries = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($value as $key => $item) {
                $entries[] = CypherHelper::escapeIdentifier((string) $key).': '.$this->toCypherLiteral($item);
            }

            return '{'.implode(', ', $entries).'}';
        }
        if (is_array($value)) {
            return '['.implode(', ', array_map(fn (mixed $item): string => $this->toCypherLiteral($item), $value)).']';
        }

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], is_string($value) ? $value : '')."'",
        };
    }

    /**
     * @return array{target: string, action: string, name: string, description: string, statement: string}
     */
    private function dropStep(string $name, string $description): array
    {
        return [
            'target' => self::TARGET,
            'action' => self::ACTION_DROP_INDEX,
            'name' => $name,
            'description' => $description,
            'statement' => sprintf('DROP INDEX %s IF EXISTS', CypherHelper::escapeIdentifier($name)),
        ];
    }

    /**
     * @param array<array-key, mixed>|null $options
     */
    public function getRawIndexName(SchemaDefinition $schema, string $propertyName, ?array $options = null): string
    {
        return SchemaIndexNameHelper::build('neo4j-raw', $schema->getName(), $propertyName, 'raw', $options);
    }

    /**
     * Neo4j does not report every option of an index back, so changed options are detected by the name: the hash of
     * the name covers the options, a change renames the index, which drops the old one and creates the new one.
     *
     * @param array<array-key, mixed>|null $options
     */
    public function getCompositeIndexName(SchemaDefinition $schema, string $indexName, ?array $options = null): string
    {
        return SchemaIndexNameHelper::build('neo4j-composite', $schema->getName(), $indexName, 'composite', $options);
    }

    public function getIndexName(SchemaDefinition $schema, string $propertyName, SchemaIndexIntent $intent): string
    {
        return SchemaIndexNameHelper::build('neo4j-property', $schema->getName(), $propertyName, $intent->value);
    }
}
