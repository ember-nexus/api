<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\MixedHelper;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;

use function Safe\json_encode;

/**
 * Calculates which changes of the Elasticsearch index of a type its schema needs.
 *
 * Elasticsearch maps unknown properties dynamically on the first write, which is fine for most properties, but wrong
 * for properties which need a specific mapping, like vectors. The plan therefore
 *
 * - creates the index with the mapping of the schema if it does not exist yet,
 * - adds fields which the schema defines and the index does not have,
 * - reports fields whose mapping differs from the schema. The type of an existing field can not be changed
 *   in place, so the step fails when the migration is run; reindexing is not part of migrations.
 *
 * Nothing is ever removed, fields of dropped properties stay in the mapping.
 *
 * Properties without a raw `elasticsearch` definition accept the mappings which dynamic mapping creates for the same
 * values (e.g. `text` for a `keyword` property, `float` for a `number`), so data which was written before the schema
 * existed does not conflict.
 *
 * @psalm-suppress MixedArgument
 * @psalm-suppress MixedAssignment
 */
class ElasticsearchMigrationPlanner
{
    public const string TARGET = 'elasticsearch';
    public const string ACTION_CREATE_INDEX = 'create-elasticsearch-index';
    public const string ACTION_UPDATE_MAPPING = 'update-elasticsearch-mapping';
    public const string ACTION_INCOMPATIBLE_MAPPING = 'incompatible-elasticsearch-mapping';

    private const array INTEGER_TYPES = ['long', 'integer', 'short', 'byte'];
    private const array FLOAT_TYPES = ['double', 'float', 'half_float', 'scaled_float'];

    public function getIndexName(SchemaDefinition $schema): string
    {
        return sprintf('%s_%s', ElementKind::NODE === $schema->getKind() ? 'node' : 'relation', strtolower($schema->getName()));
    }

    /**
     * The mapping (`properties`) which the schema needs, empty if the schema does not need any.
     *
     * @return array<string, mixed>
     */
    public function buildMapping(SchemaDefinition $schema): array
    {
        return $this->toMapping($this->buildNodes($schema->getProperties()));
    }

    /**
     * @param array<string, mixed>|null $existingProperties the `properties` of the mapping of the index, null if the index does not exist
     *
     * @return list<array<string, mixed>>
     */
    public function plan(SchemaDefinition $schema, ?array $existingProperties): array
    {
        $nodes = $this->buildNodes($schema->getProperties());
        if ([] === $nodes) {
            return [];
        }
        $index = $this->getIndexName($schema);
        if (null === $existingProperties) {
            $mapping = $this->toMapping($nodes);

            return [$this->step(
                self::ACTION_CREATE_INDEX,
                $index,
                sprintf("Create the Elasticsearch index '%s' with the mapping of the schema.", $index),
                ['method' => 'PUT', 'index' => $index, 'properties' => $mapping]
            )];
        }

        $conflicts = [];
        $missing = $this->diff($nodes, $existingProperties, '', $conflicts);
        $steps = [];
        if ([] !== $missing) {
            $steps[] = $this->step(
                self::ACTION_UPDATE_MAPPING,
                $index,
                sprintf("Add %s to the mapping of the Elasticsearch index '%s'.", $this->describeFields($missing), $index),
                ['method' => 'PUT', 'index' => $index, 'properties' => $this->toMapping($missing)]
            );
        }
        foreach ($conflicts as $path => $reason) {
            $steps[] = $this->step(
                self::ACTION_INCOMPATIBLE_MAPPING,
                $index.'.'.$path,
                sprintf("The field '%s' of the Elasticsearch index '%s' is incompatible with the schema: %s. This can not be changed in place, the step fails.", $path, $index, $reason),
                ['method' => 'NONE', 'index' => $index, 'reason' => $reason]
            );
        }

        return $steps;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function step(string $action, string $name, string $description, array $request): array
    {
        return [
            'target' => self::TARGET,
            'action' => $action,
            'name' => $name,
            'description' => $description,
            'statement' => json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     */
    private function describeFields(array $nodes): string
    {
        $paths = $this->listPaths($nodes, '');

        return 1 === count($paths) ? sprintf("the field '%s'", $paths[0]) : sprintf('the fields %s', implode(', ', array_map(static fn (string $path): string => sprintf("'%s'", $path), $paths)));
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return list<string>
     */
    private function listPaths(array $nodes, string $prefix): array
    {
        $paths = [];
        foreach ($nodes as $name => $node) {
            if (array_key_exists('properties', $node)) {
                /** @var array<string, array<string, mixed>> $nestedNodes */
                $nestedNodes = $node['properties'];
                array_push($paths, ...$this->listPaths($nestedNodes, $prefix.$name.'.'));
                continue;
            }
            $paths[] = $prefix.$name;
        }

        return $paths;
    }

    /**
     * @param array<array-key, mixed> $definitions
     *
     * @return array<string, array<string, mixed>> leaves: ['mapping' => array, 'flexible' => bool], objects: ['properties' => nodes]
     */
    private function buildNodes(array $definitions): array
    {
        $nodes = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($definitions as $name => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $node = $this->buildNode($definition);
            if (null !== $node) {
                $nodes[(string) $name] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<string, mixed>|null
     */
    private function buildNode(array $definition): ?array
    {
        $type = MixedHelper::toString($definition['type'] ?? '');
        if ('list' === $type) {
            return is_array($definition['items'] ?? null) ? $this->buildNode($definition['items']) : null;
        }
        if ('object' === $type) {
            $nested = $this->buildNodes(is_array($definition['properties'] ?? null) ? $definition['properties'] : []);

            return [] === $nested ? null : ['properties' => $nested];
        }
        if ('vector' === $type) {
            $mapping = ['type' => 'dense_vector', 'dims' => $definition['dimensions'], 'element_type' => $definition['elementType']];
            if (true === $definition['indexed']) {
                $mapping['index'] = true;
                $mapping['similarity'] = $definition['similarity'];
            } else {
                $mapping['index'] = false;
            }

            return ['mapping' => $mapping, 'flexible' => false];
        }
        if (is_array($definition['elasticsearch'] ?? null)) {
            return ['mapping' => $definition['elasticsearch'], 'flexible' => false];
        }
        $keywordField = ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]];
        $mapping = match ($type) {
            'boolean' => ['type' => 'boolean'],
            'integer' => ['type' => 'long'],
            'number' => ['type' => 'double'],
            'keyword' => ['type' => 'keyword'],
            'string', 'text' => ['type' => 'text', 'fields' => $keywordField],
            'datetime' => ['type' => 'date'],
            default => null,
        };

        return null === $mapping ? null : ['mapping' => $mapping, 'flexible' => true];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return array<string, mixed>
     */
    private function toMapping(array $nodes): array
    {
        $mapping = [];
        foreach ($nodes as $name => $node) {
            /** @var array<string, array<string, mixed>> $nestedNodes */
            $nestedNodes = $node['properties'] ?? [];
            $mapping[$name] = array_key_exists('properties', $node) ? ['properties' => $this->toMapping($nestedNodes)] : $node['mapping'];
        }

        return $mapping;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed>                $existing
     * @param array<string, string>               $conflicts by path
     *
     * @return array<string, array<string, mixed>> the nodes which the index does not have yet
     */
    private function diff(array $nodes, array $existing, string $prefix, array &$conflicts): array
    {
        $missing = [];
        foreach ($nodes as $name => $node) {
            $path = $prefix.$name;
            $current = $existing[$name] ?? null;
            if (!is_array($current)) {
                $missing[$name] = $node;
                continue;
            }
            if (array_key_exists('properties', $node)) {
                if (!array_key_exists('properties', $current) && array_key_exists('type', $current) && 'object' !== $current['type']) {
                    $conflicts[$path] = sprintf("the field has the type '%s', the schema defines an object", MixedHelper::toString($current['type']));
                    continue;
                }
                /** @var array<string, array<string, mixed>> $nestedNodes */
                $nestedNodes = $node['properties'];
                /** @var array<string, mixed> $nestedExisting */
                $nestedExisting = is_array($current['properties'] ?? null) ? $current['properties'] : [];
                $nested = $this->diff($nestedNodes, $nestedExisting, $path.'.', $conflicts);
                if ([] !== $nested) {
                    $missing[$name] = ['properties' => $nested];
                }
                continue;
            }
            /** @var array<string, mixed> $desiredMapping */
            $desiredMapping = $node['mapping'];
            /** @var array<string, mixed> $currentMapping */
            $currentMapping = $current;
            $reason = $this->findConflict($desiredMapping, true === $node['flexible'], $currentMapping);
            if (null !== $reason) {
                $conflicts[$path] = $reason;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $desired
     * @param array<string, mixed> $current
     */
    private function findConflict(array $desired, bool $flexible, array $current): ?string
    {
        $desiredType = MixedHelper::toString($desired['type']);
        $currentType = MixedHelper::toString($current['type'] ?? 'object');
        if ('dense_vector' === $desiredType) {
            if ('dense_vector' !== $currentType) {
                return sprintf("the field has the type '%s', the schema needs dense_vector", $currentType);
            }
            foreach (['dims', 'element_type'] as $key) {
                if (($current[$key] ?? null) !== $desired[$key] && !('element_type' === $key && !array_key_exists($key, $current) && 'float' === $desired[$key])) {
                    return sprintf("the field has %s '%s', the schema needs '%s'", $key, json_encode($current[$key] ?? null), json_encode($desired[$key]));
                }
            }

            return null;
        }
        if ($currentType === $desiredType) {
            return null;
        }
        if ($flexible && $this->isDynamicallyCompatible($desiredType, $currentType)) {
            return null;
        }

        return sprintf("the field has the type '%s', the schema needs '%s'", $currentType, $desiredType);
    }

    private function isDynamicallyCompatible(string $desiredType, string $currentType): bool
    {
        return match ($desiredType) {
            'long' => in_array($currentType, self::INTEGER_TYPES, true),
            'double' => in_array($currentType, self::FLOAT_TYPES, true),
            'keyword' => 'text' === $currentType,
            default => false,
        };
    }
}
