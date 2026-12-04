<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Helper\GeoJsonHelper;
use App\Helper\MixedHelper;
use App\Helper\SchemaIndexHelper;
use App\Helper\SchemaIndexNameHelper;
use App\Type\Schema\PropertyRole;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;

/**
 * Calculates which changes of the MongoDB collection of a type its schema needs: a `$jsonSchema` validator for the
 * properties which are stored in MongoDB (`object`, `list`, `vector` and `text`, including everything inside of objects
 * and lists), as a second line of defence behind the validation of the API. The validator never restricts anything else, `null` is always allowed, and it only validates
 * documents which are valid already (`validationLevel: moderate`), so old data never blocks an update.
 *
 * Validators which are not created by the schemas, which is recognized by the title, are never touched.
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedReturnStatement
 * @psalm-suppress MixedArgument
 */
class MongoMigrationPlanner
{
    public const string TARGET = 'mongodb';
    public const string VALIDATOR_TITLE = 'ember_nexus_schema';
    public const string ACTION_CREATE_COLLECTION = 'create-collection';
    public const string ACTION_UPDATE_VALIDATOR = 'update-validator';
    public const string ACTION_REMOVE_VALIDATOR = 'remove-validator';
    public const string ACTION_CREATE_INDEX = 'create-index';
    public const string ACTION_DROP_INDEX = 'drop-index';

    /**
     * The validator which the schema needs, null if it does not need one.
     *
     * @return array<string, mixed>|null
     */
    public function buildValidator(SchemaDefinition $schema): ?array
    {
        $properties = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($schema->getProperties() as $name => $definition) {
            // top-level scalars live in the graph database, only what is stored here is validated here
            $type = SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? ''));
            if (null === $type || PropertyRole::SCALAR === $type->getRole()) {
                continue;
            }
            $rule = $this->buildRule($definition);
            if (null !== $rule) {
                $properties[(string) $name] = $rule;
            }
        }
        if ([] === $properties) {
            return null;
        }
        ksort($properties);

        return ['$jsonSchema' => ['title' => self::VALIDATOR_TITLE, 'bsonType' => 'object', 'properties' => $properties]];
    }

    /**
     * The `$jsonSchema` of a property, null if the property is not validated. Everything which lives in a document is
     * validated, `null` is always allowed, as it is how properties are removed. Dates are RFC 3339 strings.
     *
     * @param array<array-key, mixed> $definition
     *
     * @return array<string, mixed>|null
     */
    private function buildRule(array $definition): ?array
    {
        $type = SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? ''));
        if (null === $type) {
            return null;
        }
        $rule = match ($type) {
            SchemaPropertyType::OBJECT => ['bsonType' => ['object', 'null']],
            SchemaPropertyType::LIST => ['bsonType' => ['array', 'null']],
            SchemaPropertyType::BOOLEAN => ['bsonType' => ['bool', 'null']],
            SchemaPropertyType::INTEGER => ['bsonType' => ['int', 'long', 'null']],
            SchemaPropertyType::NUMBER => ['bsonType' => ['int', 'long', 'double', 'decimal', 'null']],
            // dates are stored as RFC 3339 strings, like they are in documents and lists
            SchemaPropertyType::STRING, SchemaPropertyType::ELEMENT_ID, SchemaPropertyType::DATETIME => ['bsonType' => ['string', 'null']],
            SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => [
                'bsonType' => ['object', 'null'],
                'required' => ['coordinates', 'type'],
                'properties' => ['type' => ['enum' => [GeoJsonHelper::getGeometryType($type->value)]], 'coordinates' => ['bsonType' => 'array']],
            ],
            SchemaPropertyType::VECTOR => [
                'bsonType' => ['array', 'null'],
                'minItems' => $this->vectorLength($definition),
                'maxItems' => $this->vectorLength($definition),
            ],
        };
        $enum = $definition['enum'] ?? null;
        if (SchemaPropertyType::STRING === $type && is_array($enum)) {
            $rule['enum'] = [...array_values($enum), null];
        }
        if (SchemaPropertyType::OBJECT === $type) {
            $rule = [...$rule, ...$this->buildObjectRules($definition)];
        }
        if (SchemaPropertyType::LIST === $type && is_array($definition['items'] ?? null)) {
            $items = $this->buildRule($definition['items']);
            if (null !== $items) {
                $rule['items'] = $items;
            }
        }

        return $rule;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<string, mixed>
     *
     * @psalm-suppress MixedAssignment
     */
    private function buildObjectRules(array $definition): array
    {
        $rules = [];
        $additionalProperties = $definition['additionalProperties'] ?? true;
        $children = [];
        $required = [];
        foreach (is_array($definition['properties'] ?? null) ? $definition['properties'] : [] as $name => $child) {
            if (!is_array($child)) {
                continue;
            }
            // with `additionalProperties: false` every defined property has to be listed, whether it is validated or not
            $rule = $this->buildRule($child) ?? (false === $additionalProperties ? ['description' => 'defined by the schema'] : null);
            if (null !== $rule) {
                $children[(string) $name] = $rule;
            }
            if (true === ($child['required'] ?? false)) {
                $required[] = (string) $name;
            }
        }
        if ([] !== $children) {
            ksort($children);
            $rules['properties'] = $children;
        }
        if ([] !== $required) {
            sort($required);
            $rules['required'] = $required;
        }
        if (false === $additionalProperties) {
            $rules['additionalProperties'] = false;
        } elseif (is_array($additionalProperties)) {
            $rule = $this->buildRule($additionalProperties);
            if (null !== $rule) {
                $rules['additionalProperties'] = $rule;
            }
        }

        return $rules;
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private function vectorLength(array $definition): int
    {
        $dimensions = is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 0;

        return 'bit' === ($definition['elementType'] ?? null) ? intdiv($dimensions, 8) : $dimensions;
    }

    /**
     * @param array{validator: array<string, mixed>|null, indexes?: list<array{name: string, key: array<string, mixed>}>}|null $existingCollection null if the collection does not exist
     *
     * @return list<array<string, mixed>>
     */
    public function plan(SchemaDefinition $schema, ?array $existingCollection, ?StorageLayout $layout = null): array
    {
        return [...$this->planValidator($schema, $existingCollection), ...$this->planIndices($schema, $existingCollection, $layout ?? new StorageLayout($schema->getProperties()))];
    }

    /**
     * The name of the index which a property asks for, e.g. `ens_place_where_geo_1a2b3c4d`, see
     * {@see SchemaIndexNameHelper}.
     *
     * @param string $path the path of the property in the document, segments separated by dots
     */
    public function getIndexName(SchemaDefinition $schema, string $path, SchemaIndexIntent $intent): string
    {
        return SchemaIndexNameHelper::build('mongodb-property', $schema->getName(), $path, $intent->value);
    }

    /**
     * The name of the text index of the collection, MongoDB allows only one per collection: it covers every property which
     * asks for a full text index.
     */
    public function getTextIndexName(SchemaDefinition $schema): string
    {
        return SchemaIndexNameHelper::build('mongodb-text', $schema->getName(), '', 'fulltext');
    }

    /**
     * The indices which the properties ask for, at every depth: `exact` creates an ascending index, `geo` a `2dsphere`
     * index and `fulltext` adds the property to the text index. Nested properties are addressed with dots, lists need no
     * segment of their own, MongoDB indexes every element of a list (multikey indices).
     *
     * @return array<string, array<string, int|string>> keys by index name
     */
    public function getDesiredIndices(SchemaDefinition $schema, ?StorageLayout $layout = null): array
    {
        $layout ??= new StorageLayout($schema->getProperties());
        $desired = [];
        $text = [];
        foreach ($schema->getProperties() as $propertyName => $definition) {
            $propertyName = (string) $propertyName;
            $this->collectIndices($schema, $definition, $propertyName, $layout->getPlacement($propertyName, null)->storage, $desired, $text);
        }
        if ([] !== $text) {
            ksort($text);
            $desired[$this->getTextIndexName($schema)] = $text;
        }

        return $desired;
    }

    /**
     * @param array<array-key, mixed>                  $definition
     * @param array<string, array<string, int|string>> $desired
     * @param array<string, string>                    $text
     */
    private function collectIndices(SchemaDefinition $schema, array $definition, string $path, StorageBackend $primary, array &$desired, array &$text): void
    {
        foreach (SchemaIndexHelper::resolve($definition, self::TARGET, $primary) as $intent) {
            match ($intent) {
                SchemaIndexIntent::EXACT => $desired[$this->getIndexName($schema, $path, $intent)] = [$path => 1],
                SchemaIndexIntent::GEO => $desired[$this->getIndexName($schema, $path, $intent)] = [$path => '2dsphere'],
                SchemaIndexIntent::FULLTEXT => $text[$path] = 'text',
                SchemaIndexIntent::VECTOR => null,
            };
        }
        $type = SchemaPropertyType::tryFrom(is_string($definition['type'] ?? null) ? $definition['type'] : '');
        if (SchemaPropertyType::OBJECT === $type && is_array($definition['properties'] ?? null)) {
            foreach ($definition['properties'] as $name => $child) {
                if (is_array($child)) {
                    $this->collectIndices($schema, $child, $path.'.'.(string) $name, StorageBackend::MONGODB, $desired, $text);
                }
            }
        }
        if (SchemaPropertyType::LIST === $type && is_array($definition['items'] ?? null)) {
            $this->collectIndices($schema, $definition['items'], $path, StorageBackend::MONGODB, $desired, $text);
        }
    }

    /**
     * Indices which the schema asks for and the ones of earlier schemas which it does not ask for anymore. Indices
     * without the prefix of the schemas are never touched.
     *
     * @param array{validator: array<string, mixed>|null, indexes?: list<array{name: string, key: array<string, mixed>}>}|null $existingCollection
     *
     * @return list<array<string, mixed>>
     */
    private function planIndices(SchemaDefinition $schema, ?array $existingCollection, StorageLayout $layout): array
    {
        $desired = $this->getDesiredIndices($schema, $layout);
        $existing = [];
        foreach ($existingCollection['indexes'] ?? [] as $index) {
            if (str_starts_with($index['name'], SchemaIndexNameHelper::PREFIX)) {
                $existing[$index['name']] = $index['key'];
            }
        }
        $collection = $schema->getName();
        $steps = [];
        foreach ($existing as $name => $key) {
            if (!array_key_exists($name, $desired) || $desired[$name] !== $key) {
                $steps[] = $this->step(
                    self::ACTION_DROP_INDEX,
                    $name,
                    sprintf("Drop the index '%s' of the MongoDB collection '%s', the schema does not ask for it anymore.", $name, $collection),
                    ['operation' => 'drop-index', 'collection' => $collection, 'name' => $name]
                );
                unset($existing[$name]);
            }
        }
        foreach ($desired as $name => $key) {
            if (!array_key_exists($name, $existing)) {
                $steps[] = $this->step(
                    self::ACTION_CREATE_INDEX,
                    $name,
                    $this->describeIndex($key, $collection),
                    ['operation' => 'create-index', 'collection' => $collection, 'name' => $name, 'key' => $key]
                );
            }
        }

        return $steps;
    }

    /**
     * @param array<string, int|string> $key
     */
    private function describeIndex(array $key, string $collection): string
    {
        $first = (string) array_key_first($key);

        return match ($key[$first]) {
            'text' => sprintf("Create the text index on the properties %s of the MongoDB collection '%s'.", implode(', ', array_map(static fn (string $path): string => "'".$path."'", array_keys($key))), $collection),
            '2dsphere' => sprintf("Create a 2dsphere index on property '%s' of the MongoDB collection '%s'.", $first, $collection),
            default => sprintf("Create an index on property '%s' of the MongoDB collection '%s'.", $first, $collection),
        };
    }

    /**
     * @param array{validator: array<string, mixed>|null, indexes?: list<array{name: string, key: array<string, mixed>}>}|null $existingCollection
     *
     * @return list<array<string, mixed>>
     */
    private function planValidator(SchemaDefinition $schema, ?array $existingCollection): array
    {
        $desired = $this->buildValidator($schema);
        $collection = $schema->getName();
        if (null === $existingCollection) {
            return null === $desired ? [] : [$this->step(
                self::ACTION_CREATE_COLLECTION,
                $collection,
                sprintf("Create the MongoDB collection '%s' with the validator of the schema.", $collection),
                ['operation' => 'create', 'collection' => $collection, 'validator' => $desired]
            )];
        }
        $existing = $existingCollection['validator'];
        if (null !== $existing && [] !== $existing && self::VALIDATOR_TITLE !== (is_array($existing['$jsonSchema'] ?? null) ? ($existing['$jsonSchema']['title'] ?? null) : null)) {
            return [];
        }
        $existingIsOurs = null !== $existing && [] !== $existing;
        if (null === $desired) {
            return $existingIsOurs ? [$this->step(
                self::ACTION_REMOVE_VALIDATOR,
                $collection,
                sprintf("Remove the validator of the MongoDB collection '%s', the schema does not need one anymore.", $collection),
                ['operation' => 'remove', 'collection' => $collection]
            )] : [];
        }
        if ($existingIsOurs && $this->normalize($existing) === $this->normalize($desired)) {
            return [];
        }

        return [$this->step(
            self::ACTION_UPDATE_VALIDATOR,
            $collection,
            sprintf("Set the validator of the MongoDB collection '%s' to the properties of the schema.", $collection),
            ['operation' => 'update', 'collection' => $collection, 'validator' => $desired]
        )];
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
            'statement' => $request,
        ];
    }

    /**
     * @param array<string, mixed> $value
     */
    private function normalize(array $value): string
    {
        return json_encode($this->sortRecursively($value), JSON_THROW_ON_ERROR);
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
