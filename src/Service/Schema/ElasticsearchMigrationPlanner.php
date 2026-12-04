<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\MixedHelper;
use App\Helper\SchemaIndexHelper;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaPropertyType;

use function Safe\json_encode;
use function Safe\preg_replace;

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
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class ElasticsearchMigrationPlanner
{
    public const string TARGET = 'elasticsearch';
    public const string ACTION_CREATE_INDEX = 'create-elasticsearch-index';
    public const string ACTION_UPDATE_MAPPING = 'update-elasticsearch-mapping';
    public const string ACTION_INCOMPATIBLE_MAPPING = 'incompatible-elasticsearch-mapping';

    private const array INTEGER_TYPES = ['long', 'integer', 'short', 'byte'];
    private const array FLOAT_TYPES = ['double', 'float', 'half_float', 'scaled_float'];

    public const string TEMPLATE_PREFIX = 'ember_';

    /**
     * The dynamic templates of the index which map the further properties of objects, whose definition says what type
     * they have. Templates which are not created by schemas have another name and are never touched.
     *
     * @return list<array<string, array<string, mixed>>>
     */
    public function buildDynamicTemplates(SchemaDefinition $schema): array
    {
        $templates = [];
        foreach ($this->collectTemplates($schema->getProperties(), '') as $name => $template) {
            $templates[] = [$name => $template];
        }

        return $templates;
    }

    /**
     * @param array<array-key, mixed> $definitions
     *
     * @return array<string, array<string, mixed>>
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress PossiblyInvalidOperand
     */
    private function collectTemplates(array $definitions, string $prefix): array
    {
        $templates = [];
        foreach ($definitions as $name => $definition) {
            if (!is_array($definition) || 'object' !== ($definition['type'] ?? null)) {
                continue;
            }
            $path = $prefix.$name;
            if (is_array($definition['properties'] ?? null)) {
                $templates = [...$templates, ...$this->collectTemplates($definition['properties'], $path.'.')];
            }
            if (!is_array($definition['additionalProperties'] ?? null)) {
                continue;
            }
            $node = $this->buildNode($definition['additionalProperties']);
            if (null === $node || array_key_exists('properties', $node)) {
                continue;
            }
            $templates[self::TEMPLATE_PREFIX.preg_replace('/[^A-Za-z0-9_]/', '_', $path)] = ['path_match' => $path.'.*', 'mapping' => $node['mapping']];
        }

        return $templates;
    }

    public function getIndexName(SchemaDefinition $schema): string
    {
        return sprintf('%s_%s', ElementKind::NODE === $schema->getKind() ? 'node' : 'relation', strtolower($schema->getName()));
    }

    /**
     * The default limits of Elasticsearch for the mapping of one index (`index.mapping.total_fields.limit` and
     * `index.mapping.depth.limit`). A schema whose mapping exceeds them can't be applied.
     */
    public const int MAX_MAPPED_FIELDS = 1000;
    public const int MAX_MAPPING_DEPTH = 20;

    /**
     * Problems of the schema which make its mapping impossible, checked when the schema is saved.
     *
     * @return list<string>
     */
    public function findLimitViolations(SchemaDefinition $schema): array
    {
        [$fields, $depth] = $this->measureMapping($this->buildMapping($schema), 1);
        $violations = [];
        if ($fields > self::MAX_MAPPED_FIELDS) {
            $violations[] = sprintf('the Elasticsearch mapping of the schema needs %d fields, Elasticsearch allows %d per index. Exclude properties from the search or define fewer properties.', $fields, self::MAX_MAPPED_FIELDS);
        }
        if ($depth > self::MAX_MAPPING_DEPTH) {
            $violations[] = sprintf('the Elasticsearch mapping of the schema is nested %d levels deep, Elasticsearch allows %d. Exclude the deep properties from the search or flatten them.', $depth, self::MAX_MAPPING_DEPTH);
        }

        return $violations;
    }

    /**
     * Counts the fields like Elasticsearch does: every field, object field and multi-field (`fields`) is one field,
     * the depth is the number of nested objects, fields at the top level have the depth 1.
     *
     * @param array<array-key, mixed> $properties
     *
     * @return array{int, int} number of fields, depth
     */
    private function measureMapping(array $properties, int $depth): array
    {
        $fields = 0;
        $maxDepth = [] === $properties ? 0 : $depth;
        /** @psalm-suppress MixedAssignment */
        foreach ($properties as $field) {
            ++$fields;
            if (!is_array($field)) {
                continue;
            }
            if (is_array($field['fields'] ?? null)) {
                $fields += count($field['fields']);
            }
            if (is_array($field['properties'] ?? null)) {
                [$nestedFields, $nestedDepth] = $this->measureMapping($field['properties'], $depth + 1);
                $fields += $nestedFields;
                $maxDepth = max($maxDepth, $nestedDepth);
            }
        }

        return [$fields, $maxDepth];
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
     * @param array<string, mixed>|null  $existingProperties the `properties` of the mapping of the index, null if the index does not exist
     * @param list<array<string, mixed>> $existingTemplates  the `dynamic_templates` of the mapping of the index
     *
     * @return list<array<string, mixed>>
     */
    public function plan(SchemaDefinition $schema, ?array $existingProperties, ?string $serverVersion = null, array $existingTemplates = []): array
    {
        $nodes = $this->buildNodes($schema->getProperties());
        $desiredTemplates = $this->buildDynamicTemplates($schema);
        if ([] === $nodes && [] === $desiredTemplates) {
            return [];
        }
        $foreignTemplates = array_values(array_filter($existingTemplates, static fn (array $template): bool => !str_starts_with((string) array_key_first($template), self::TEMPLATE_PREFIX)));
        $ownTemplates = array_values(array_filter($existingTemplates, static fn (array $template): bool => str_starts_with((string) array_key_first($template), self::TEMPLATE_PREFIX)));
        $templatesDiffer = json_encode($this->sortRecursively($ownTemplates)) !== json_encode($this->sortRecursively($desiredTemplates));
        $allTemplates = [...$foreignTemplates, ...$desiredTemplates];
        $index = $this->getIndexName($schema);
        $unsupported = [];
        foreach ($this->findVersionRequirements($schema->getProperties(), '') as $path => [$feature, $minimumVersion]) {
            if (null !== $serverVersion && !version_compare($serverVersion, $minimumVersion, '>=')) {
                $reason = sprintf('%s needs Elasticsearch %s or newer, this is %s', $feature, $minimumVersion, $serverVersion);
                $unsupported[] = $this->step(
                    self::ACTION_INCOMPATIBLE_MAPPING,
                    $index.'.'.$path,
                    sprintf("The field '%s' of the Elasticsearch index '%s' can not be provided: %s. The step fails.", $path, $index, $reason),
                    ['method' => 'NONE', 'index' => $index, 'reason' => $reason]
                );
            }
        }
        if ([] !== $unsupported) {
            // before everything else, so that a failing migration has not changed anything yet
            return [...$unsupported, ...$this->plan($schema, $existingProperties, null, $existingTemplates)];
        }
        if (null === $existingProperties) {
            $request = ['method' => 'PUT', 'index' => $index, 'properties' => $this->toMapping($nodes)];
            if ([] !== $desiredTemplates) {
                $request['dynamic_templates'] = $allTemplates;
            }

            return [$this->step(
                self::ACTION_CREATE_INDEX,
                $index,
                sprintf("Create the Elasticsearch index '%s' with the mapping of the schema.", $index),
                $request
            )];
        }

        $conflicts = [];
        $missing = $this->diff($nodes, $existingProperties, '', $conflicts);
        $steps = [];
        if ([] !== $missing || $templatesDiffer) {
            $request = ['method' => 'PUT', 'index' => $index, 'properties' => $this->toMapping($missing)];
            $parts = [];
            if ([] !== $missing) {
                $parts[] = sprintf('Add %s', $this->describeFields($missing));
            }
            if ($templatesDiffer) {
                $request['dynamic_templates'] = $allTemplates;
                $parts[] = 'Set the dynamic templates for the typed additional properties';
            }
            $steps[] = $this->step(
                self::ACTION_UPDATE_MAPPING,
                $index,
                sprintf("%s of the mapping of the Elasticsearch index '%s'.", implode(' and ', $parts), $index),
                $request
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
        $step = [
            'target' => self::TARGET,
            'action' => $action,
            'name' => $name,
            'description' => $description,
            'statement' => $request,
        ];
        if (self::ACTION_INCOMPATIBLE_MAPPING === $action) {
            // incompatible steps always fail, so they run before anything is changed
            $step['blocking'] = true;
        }

        return $step;
    }

    /**
     * The features of the properties which only newer versions of Elasticsearch have.
     *
     * @param array<array-key, mixed> $definitions
     *
     * @return array<string, array{string, string}> by path, the feature and the first version which has it
     */
    private function findVersionRequirements(array $definitions, string $prefix): array
    {
        $requirements = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($definitions as $name => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $path = $prefix.$name;
            $type = SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? ''));
            if (SchemaPropertyType::OBJECT === $type && is_array($definition['properties'] ?? null)) {
                $requirements = [...$requirements, ...$this->findVersionRequirements($definition['properties'], $path.'.')];
                continue;
            }
            if (SchemaPropertyType::VECTOR !== $type) {
                continue;
            }
            $elementType = MixedHelper::toString($definition['elementType'] ?? 'float');
            if ('bit' === $elementType) {
                $requirements[$path] = ['bit vectors', '8.15'];
            } elseif ('byte' === $elementType) {
                $requirements[$path] = ['byte vectors', '8.6'];
            } elseif (in_array(SchemaIndexIntent::VECTOR, SchemaIndexHelper::resolve($definition, self::TARGET), true)) {
                $requirements[$path] = ['vector indices', '8.0'];
            }
        }

        return $requirements;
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
                if ([] === $nestedNodes) {
                    $paths[] = $prefix.$name;
                    continue;
                }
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
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function buildNode(array $definition): ?array
    {
        // unknown types are rejected when a schema is parsed
        $type = SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? ''));
        if (null === $type) {
            return null;
        }
        if (SchemaPropertyType::LIST === $type) {
            return is_array($definition['items'] ?? null) ? $this->buildNode($definition['items']) : null;
        }
        if (SchemaPropertyType::OBJECT === $type) {
            $nested = $this->buildNodes(is_array($definition['properties'] ?? null) ? $definition['properties'] : []);
            $dynamic = false === ($definition['additionalProperties'] ?? true) ? 'strict' : null;
            if ([] === $nested && null === $dynamic) {
                return null;
            }

            return null === $dynamic ? ['properties' => $nested] : ['properties' => $nested, 'dynamic' => $dynamic];
        }
        if (SchemaPropertyType::VECTOR === $type) {
            $mapping = ['type' => 'dense_vector', 'dims' => $definition['dimensions'], 'element_type' => $definition['elementType']];
            if (in_array(SchemaIndexIntent::VECTOR, SchemaIndexHelper::resolve($definition, self::TARGET), true)) {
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
        // like the dynamic mapping of Elasticsearch: longer values are not indexed as keyword, so they can not be found by
        // their exact value; the text field still finds their words. A raw `elasticsearch` mapping can set another limit.
        $keywordField = ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]];
        $intents = SchemaPropertyType::STRING === $type ? SchemaIndexHelper::resolve($definition, self::TARGET) : [];
        if ([] !== $intents) {
            // asked for explicitly, so the mapping has to be exactly this and does not accept what dynamic mapping made
            $fulltext = in_array(SchemaIndexIntent::FULLTEXT, $intents, true);
            $exact = in_array(SchemaIndexIntent::EXACT, $intents, true);
            $mapping = match (true) {
                $fulltext && $exact => ['type' => 'text', 'fields' => $keywordField],
                $fulltext => ['type' => 'text'],
                default => ['type' => 'keyword', 'ignore_above' => 256],
            };

            return ['mapping' => $mapping, 'flexible' => false];
        }
        // lists, objects and vectors returned above, a missing case of a new type is reported here
        $mapping = match ($type) {
            SchemaPropertyType::BOOLEAN => ['type' => 'boolean'],
            SchemaPropertyType::INTEGER => ['type' => 'long'],
            SchemaPropertyType::NUMBER => ['type' => 'double'],
            SchemaPropertyType::ELEMENT_ID => ['type' => 'keyword'],
            // the values of an enum are identifiers, not text
            SchemaPropertyType::STRING => is_array($definition['enum'] ?? null) ? ['type' => 'keyword'] : ['type' => 'text', 'fields' => $keywordField],
            SchemaPropertyType::DATETIME => ['type' => 'date'],
            SchemaPropertyType::POINT => ['type' => 'geo_point', 'ignore_malformed' => true],
            SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => ['type' => 'geo_shape', 'ignore_malformed' => true],
        };

        return ['mapping' => $mapping, 'flexible' => !str_starts_with($mapping['type'], 'geo_')];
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
            if (!array_key_exists('properties', $node)) {
                $mapping[$name] = $node['mapping'];
                continue;
            }
            /** @var array<string, array<string, mixed>> $nestedNodes */
            $nestedNodes = $node['properties'];
            $object = [] === $nestedNodes ? ['type' => 'object'] : ['properties' => $this->toMapping($nestedNodes)];
            if (array_key_exists('dynamic', $node)) {
                $object['dynamic'] = $node['dynamic'];
            }
            $mapping[$name] = $object;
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
                $desiredDynamic = MixedHelper::toString($node['dynamic'] ?? 'true');
                $currentDynamic = is_bool($current['dynamic'] ?? null) ? ($current['dynamic'] ? 'true' : 'false') : MixedHelper::toString($current['dynamic'] ?? 'true');
                if ([] !== $nested || $desiredDynamic !== $currentDynamic) {
                    $missing[$name] = ['properties' => $nested];
                    if ($desiredDynamic !== $currentDynamic) {
                        $missing[$name]['dynamic'] = $desiredDynamic;
                    }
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
     * Compares the mapping of a field with the one which the schema needs. Only keys which the desired mapping sets are
     * compared, everything else is left to Elasticsearch, whose defaults differ between versions: a key which the
     * field does not report has the default of Elasticsearch, which is only known for some keys.
     *
     * @param array<array-key, mixed> $desired
     * @param array<array-key, mixed> $current
     */
    private function findConflict(array $desired, bool $flexible, array $current): ?string
    {
        $desiredType = MixedHelper::toString($desired['type']);
        $currentType = MixedHelper::toString($current['type'] ?? 'object');
        if ($currentType !== $desiredType && !($flexible && $this->isDynamicallyCompatible($desiredType, $currentType))) {
            return sprintf("the field has the type '%s', the schema needs '%s'", $currentType, $desiredType);
        }
        if ($flexible || $currentType !== $desiredType) {
            // the mapping was not asked for explicitly, dynamic mapping is fine
            return null;
        }
        foreach ($desired as $key => $value) {
            if ('type' === $key) {
                continue;
            }
            if ('fields' === $key && is_array($value)) {
                $reason = $this->findFieldsConflict($value, is_array($current['fields'] ?? null) ? $current['fields'] : []);
                if (null !== $reason) {
                    return $reason;
                }
                continue;
            }
            if (!array_key_exists($key, $current)) {
                if ($this->isImplicitDefault($desiredType, $key, $value)) {
                    continue;
                }

                return sprintf("the field has no %s, the schema needs '%s'", $key, json_encode($value));
            }
            if (json_encode($this->sortRecursively($current[$key])) !== json_encode($this->sortRecursively($value))) {
                return sprintf("the field has %s '%s', the schema needs '%s'", $key, json_encode($current[$key]), json_encode($value));
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $desired
     * @param array<array-key, mixed> $current
     */
    private function findFieldsConflict(array $desired, array $current): ?string
    {
        foreach ($desired as $name => $mapping) {
            $field = $current[$name] ?? null;
            if (!is_array($field)) {
                return sprintf("the field has no sub field '%s', the schema needs it", $name);
            }
            if (is_array($mapping)) {
                $reason = $this->findConflict($mapping, false, $field);
                if (null !== $reason) {
                    return sprintf("sub field '%s': %s", $name, $reason);
                }
            }
        }

        return null;
    }

    /**
     * Whether a key which Elasticsearch does not report has the wanted value anyway. The defaults of `dense_vector` depend
     * on the version of Elasticsearch, so nothing is assumed there.
     */
    private function isImplicitDefault(string $type, int|string $key, mixed $value): bool
    {
        if ('dense_vector' === $type) {
            return !in_array($key, ['dims', 'element_type'], true) || ('element_type' === $key && 'float' === $value);
        }

        return match ($key) {
            'index', 'doc_values', 'norms' => true === $value,
            'store' => false === $value,
            default => false,
        };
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

    private function sortRecursively(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $key => $item) {
            $value[$key] = $this->sortRecursively($item);
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
