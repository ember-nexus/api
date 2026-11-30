<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;

use function Safe\preg_replace;

/**
 * Calculates which changes of the primary database (Neo4j) the schema of a type needs: a property index for every
 * property which is defined at the top level of the schema, so that searching and sorting by it is fast.
 *
 * - `boolean`, `integer`, `number`, `keyword` and `datetime` properties get a range index.
 * - `string` properties get a text index.
 * - `text` (stored outside of the database), `object` and `list` properties are not indexed.
 *
 * The plan is calculated from the schema and the indices which exist, it does not depend on earlier versions of the
 * schema. Indices which are managed by the schemas have the prefix {@see self::INDEX_PREFIX}, all other indices are
 * never touched.
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 * @psalm-suppress PossiblyInvalidOperand
 */
class SchemaMigrationPlanner
{
    public const string INDEX_PREFIX = 'ember_schema_';

    public const string TARGET = 'neo4j';
    public const string ACTION_CREATE_INDEX = 'create-index';
    public const string ACTION_DROP_INDEX = 'drop-index';

    /**
     * @param list<array{name: string, labelsOrTypes: list<string>}> $existingIndices the indices of the database
     *
     * @return list<array{target: string, action: string, name: string, description: string, statement: string}>
     */
    public function plan(SchemaDefinition $schema, array $existingIndices): array
    {
        $desired = [];
        foreach ($schema->getProperties() as $propertyName => $definition) {
            $indexType = match ($definition['type'] ?? null) {
                'boolean', 'integer', 'number', 'keyword', 'datetime' => 'RANGE',
                'string' => 'TEXT',
                default => null,
            };
            if (null === $indexType) {
                continue;
            }
            $desired[$this->getIndexName($schema, (string) $propertyName)] = [(string) $propertyName, $indexType];
        }

        $existing = [];
        foreach ($existingIndices as $index) {
            if (str_starts_with($index['name'], self::INDEX_PREFIX) && $index['labelsOrTypes'] === [$schema->getName()]) {
                $existing[$index['name']] = true;
            }
        }

        $steps = [];
        foreach (array_keys($existing) as $name) {
            if (!array_key_exists($name, $desired)) {
                $steps[] = [
                    'target' => self::TARGET,
                    'action' => self::ACTION_DROP_INDEX,
                    'name' => $name,
                    'description' => sprintf("Drop the index '%s', its property is not indexed by the schema anymore.", $name),
                    'statement' => sprintf('DROP INDEX %s IF EXISTS', $this->quote($name)),
                ];
            }
        }
        foreach ($desired as $name => [$propertyName, $indexType]) {
            if (array_key_exists($name, $existing)) {
                continue;
            }
            $steps[] = [
                'target' => self::TARGET,
                'action' => self::ACTION_CREATE_INDEX,
                'name' => $name,
                'description' => sprintf("Create a %s index on property '%s'.", strtolower($indexType), $propertyName),
                'statement' => sprintf(
                    'CREATE %s INDEX %s IF NOT EXISTS FOR %s ON (e.%s)',
                    $indexType,
                    $this->quote($name),
                    ElementKind::NODE === $schema->getKind()
                        ? sprintf('(e:%s)', $this->quote($schema->getName()))
                        : sprintf('()-[e:%s]-()', $this->quote($schema->getName())),
                    $this->quote($propertyName)
                ),
            ];
        }

        return $steps;
    }

    public function getIndexName(SchemaDefinition $schema, string $propertyName): string
    {
        return self::INDEX_PREFIX.preg_replace('/[^A-Za-z0-9_]/', '_', $schema->getName().'_'.$propertyName);
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
