<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Type\Schema\SchemaDefinition;

/**
 * Calculates which changes of the MongoDB collection of a type its schema needs: a `$jsonSchema` validator for the
 * properties which are stored in MongoDB (`object`, `list`, `vector` and `text`), as a second line of defence behind the
 * validation of the API. The validator never restricts anything else, `null` is always allowed, and it only validates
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
            $rule = match ($definition['type'] ?? null) {
                'object' => ['bsonType' => ['object', 'null']],
                'list' => ['bsonType' => ['array', 'null']],
                'text' => ['bsonType' => ['string', 'null']],
                'vector' => [
                    'bsonType' => ['array', 'null'],
                    'minItems' => $this->vectorLength($definition),
                    'maxItems' => $this->vectorLength($definition),
                ],
                default => null,
            };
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
     * @param array<string, mixed> $definition
     */
    private function vectorLength(array $definition): int
    {
        $dimensions = is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 0;

        return 'bit' === ($definition['elementType'] ?? null) ? intdiv($dimensions, 8) : $dimensions;
    }

    /**
     * @param array{validator: array<string, mixed>|null}|null $existingCollection null if the collection does not exist
     *
     * @return list<array<string, mixed>>
     */
    public function plan(SchemaDefinition $schema, ?array $existingCollection): array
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
            'statement' => json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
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
