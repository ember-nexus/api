<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\ElementKind;
use App\Type\Schema\PropertyVisibility;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use EmberNexusBundle\Service\EmberNexusConfiguration;

use function Safe\json_encode;

/**
 * The schemas of the types which the API defines itself, e.g. `User`, `Token` or `SavedSearch`.
 *
 * The definitions live in code. Their Schema nodes are written by `schema:sync` and while backups are loaded, and
 * whatever a stored node says about a built-in property, the definition of the code wins whenever a schema is used
 * ({@see getEffectiveDefinition()}) and clients can't save a conflicting definition ({@see assertNoConflicts()}).
 * Everything else of a built-in schema, e.g. additional properties, can be extended by clients.
 *
 * A built-in schema declares the properties which the API writes itself, except the ones which start with `_`: those are
 * internal to the API and can't be part of any schema. Secrets and machine state (e.g. the hash of a token or the chunk
 * list of an upload) are `internal`, they are never part of responses.
 *
 * The properties which the API sets on every element (`createdAt`, `updatedAt`, `createdBy` and `updatedBy`) are part of
 * the effective schema of every type, with a fixed definition. Clients can't redefine them either, they can only add an
 * `index` to them.
 */
class BuiltInSchemaProvider
{
    /**
     * The name of the schema which holds the settings for all types, e.g. which database stores which role of properties.
     */
    public const string DEFAULT_SCHEMA_NAME = 'default';
    public const string SCHEMA_LABEL = 'Schema';
    public const string SCHEMA_REVISION_LABEL = 'SchemaRevision';
    public const string MIGRATION_LABEL = 'Migration';
    public const string WORKER_LABEL = 'Worker';
    public const string HAS_REVISION_TYPE = 'HAS_REVISION';
    public const string HAS_MIGRATION_TYPE = 'HAS_MIGRATION';
    public const string RUNS_AS_TYPE = 'RUNS_AS';

    /**
     * Node labels which are managed by the schema feature itself. Clients can't create, change or delete them with the
     * generic element endpoints.
     */
    public const array MANAGED_LABELS = [self::SCHEMA_LABEL, self::SCHEMA_REVISION_LABEL, self::MIGRATION_LABEL, self::WORKER_LABEL];

    /**
     * The managed node labels and the relation types which connect them. Clients can neither create, change nor delete
     * elements of these types with the generic element endpoints.
     */
    public const array MANAGED_TYPES = [...self::MANAGED_LABELS, self::HAS_REVISION_TYPE, self::HAS_MIGRATION_TYPE, self::RUNS_AS_TYPE];

    /**
     * The properties which the API sets on every node and relation, with their fixed definitions.
     */
    public const array DEFAULT_PROPERTIES = [
        'createdAt' => ['type' => 'datetime', 'required' => false],
        'updatedAt' => ['type' => 'datetime', 'required' => false],
        'createdBy' => ['type' => 'elementId', 'required' => false],
        'updatedBy' => ['type' => 'elementId', 'required' => false],
    ];

    /**
     * @var array<string, SchemaDefinition>|null
     */
    private ?array $definitions = null;

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @return array<string, SchemaDefinition> by type name
     */
    public function getAll(): array
    {
        if (null !== $this->definitions) {
            return $this->definitions;
        }
        $definitions = [
            $this->node('User', [
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier() => $this->property('string', index: 'exact'),
            ]),
            $this->node('Token', [
                'name' => $this->property('string'),
                'hash' => $this->property('string', visibility: PropertyVisibility::INTERNAL),
                'expirationDate' => $this->property('datetime'),
                'state' => $this->property('string', enum: ['ACTIVE', 'REVOKED', 'EXPIRED']),
                'capabilities' => [...$this->property('list'), 'items' => ['type' => 'string', 'nullable' => false]],
            ]),
            $this->node('Upload', [
                'uploadLength' => $this->property('integer'),
                'uploadOffset' => $this->property('integer', required: true),
                'uploadComplete' => $this->property('boolean', required: true),
                'uploadTarget' => $this->property('elementId', required: true),
                'uploadOwner' => $this->property('elementId', required: true),
                'extension' => $this->property('string', required: true),
                'expires' => $this->property('datetime', required: true),
                'chunkIds' => [...$this->property('list', visibility: PropertyVisibility::INTERNAL), 'items' => ['type' => 'string', 'nullable' => false]],
                'lastChunkId' => $this->property('string', visibility: PropertyVisibility::INTERNAL),
                'hashState' => $this->property('string', visibility: PropertyVisibility::INTERNAL),
                'targetHadFileAtCreation' => $this->property('boolean'),
                'finalizationState' => $this->property('string', enum: ['finalizing', 'completed', 'failed']),
                'finalizationError' => $this->property('string'),
            ]),
            $this->node('Group'),
            $this->node('ExternalCollection', [
                'name' => $this->property('string'),
                'elementType' => $this->property('string', required: true),
            ]),
            $this->node('SavedSearch', [
                'query' => $this->property('object'),
            ]),
            $this->node(self::SCHEMA_LABEL, [
                'name' => $this->property('string', required: true, index: 'exact'),
                'kind' => $this->property('string', required: true),
                'mode' => $this->property('string', required: true),
                'version' => $this->property('integer', required: true),
                'builtIn' => $this->property('boolean', required: true),
                'properties' => $this->property('object'),
                'files' => $this->property('object'),
                'rules' => $this->property('list'),
                'placement' => $this->property('object'),
                'indices' => $this->property('object'),
            ]),
            $this->node(self::SCHEMA_REVISION_LABEL, [
                'schemaName' => $this->property('string', required: true),
                'kind' => $this->property('string', required: true),
                'schemaVersion' => $this->property('integer', required: true),
                'action' => $this->property('string', required: true),
                'changes' => [...$this->property('list', required: true), 'items' => ['type' => 'string', 'nullable' => false]],
            ]),
            $this->node(self::MIGRATION_LABEL, [
                'schemaName' => $this->property('string', required: true),
                'kind' => $this->property('string', required: true),
                'schemaVersion' => $this->property('integer', required: true),
                'status' => $this->property('string', required: true, enum: ['pending', 'queued', 'running', 'succeeded', 'failed', 'cancelled']),
                'stepCount' => $this->property('integer', required: true),
                'queuedAt' => $this->property('string'),
                'startedAt' => $this->property('string'),
                'finishedAt' => $this->property('string'),
                'error' => $this->property('string'),
            ]),
            $this->node(self::WORKER_LABEL, [
                'name' => $this->property('string', required: true, index: 'exact'),
                'description' => $this->property('string'),
                'enabled' => $this->property('boolean', required: true),
                'priority' => $this->property('integer', required: true),
                'exclusiveKey' => $this->property('string'),
                'events' => [...$this->property('list', required: true), 'items' => ['type' => 'string', 'nullable' => false]],
                'types' => [...$this->property('list', required: true), 'items' => ['type' => 'string', 'nullable' => false]],
                'rule' => $this->property('string'),
                'renditions' => [...$this->property('list'), 'items' => ['type' => 'string', 'nullable' => false]],
                'rulePrevious' => $this->property('boolean', visibility: PropertyVisibility::INTERNAL),
            ]),
            new SchemaDefinition(ElementKind::RELATION, self::HAS_REVISION_TYPE, builtIn: true),
            new SchemaDefinition(ElementKind::RELATION, self::HAS_MIGRATION_TYPE, builtIn: true),
            new SchemaDefinition(ElementKind::RELATION, self::RUNS_AS_TYPE, builtIn: true),
        ];
        $this->definitions = [];
        foreach ($definitions as $definition) {
            $this->definitions[$definition->getName()] = $definition;
        }

        return $this->definitions;
    }

    public function get(string $name): ?SchemaDefinition
    {
        return $this->getAll()[$name] ?? null;
    }

    public function isManagedLabel(?string $label): bool
    {
        return null !== $label && in_array($label, self::MANAGED_LABELS, true);
    }

    public function isManagedType(?string $type): bool
    {
        return null !== $type && in_array($type, self::MANAGED_TYPES, true);
    }

    /**
     * The definition which applies to elements: the stored one, with the built-in properties of the code on top of it
     * and at least the strictness of the built-in schema.
     */
    public function getEffectiveDefinition(SchemaDefinition $stored): SchemaDefinition
    {
        $builtIn = $this->get($stored->getName());
        $fixedProperties = self::DEFAULT_PROPERTIES;
        $mode = $stored->getMode();
        if (null !== $builtIn && $builtIn->getKind() === $stored->getKind()) {
            $fixedProperties = [...$fixedProperties, ...$builtIn->getProperties()];
            $mode = $stored->getMode()->getStrictness() >= $builtIn->getMode()->getStrictness() ? $stored->getMode() : $builtIn->getMode();
        }

        return $stored->withDefinition($mode, self::mergeProperties($stored->getProperties(), $fixedProperties), $stored->getFiles(), $stored->getRules(), $stored->getPlacement(), $stored->getIndices());
    }

    /**
     * The properties of the client with the fixed definitions on top of them. The settings of the fixed definition win,
     * the settings which it leaves out (the `index` of the client) are kept.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, array<string, mixed>> $fixedProperties
     *
     * @return array<string, array<string, mixed>>
     */
    public static function mergeProperties(array $properties, array $fixedProperties): array
    {
        foreach ($fixedProperties as $name => $fixed) {
            $properties[$name] = [...($properties[$name] ?? []), ...$fixed];
        }

        return $properties;
    }

    /**
     * Clients extend built-in schemas, they don't overrule them: the definition of a built-in property wins, and is added
     * to the definition of the client where it leaves settings out (e.g. the index of the user identifier). A client
     * definition which contradicts it, or a weaker mode, is rejected.
     *
     * @param array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules?: list<array<string, string>>, placement?: array<string, mixed>|null, indices?: array<string, mixed>|null} $definition
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     *
     * @throws Client400BadContentException
     */
    public function assertNoConflicts(string $name, ElementKind $kind, array $definition): void
    {
        foreach (self::DEFAULT_PROPERTIES as $propertyName => $defaultProperty) {
            if (array_key_exists($propertyName, $definition['properties']) && !self::isSubset(self::withoutIndex($definition['properties'][$propertyName]), $defaultProperty)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property '%s' is set by the API on every element, it is defined as %s and can't be changed. Only an index can be added to it.", $propertyName, json_encode($defaultProperty, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
            }
        }
        $builtIn = $this->get($name);
        $builtInProperties = null !== $builtIn && $builtIn->getKind() === $kind ? $builtIn->getProperties() : [];
        foreach ($definition['properties'] as $propertyName => $property) {
            if (PropertyVisibility::INTERNAL->value === ($property['visibility'] ?? null) && PropertyVisibility::INTERNAL->value !== ($builtInProperties[$propertyName]['visibility'] ?? null)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The visibility of the property '%s' can not be internal, it is reserved for the built-in schemas of the API. Use public or hidden.", $propertyName));
            }
        }
        if (null === $builtIn || $builtIn->getKind() !== $kind) {
            return;
        }
        if ([] !== ($definition['rules'] ?? [])) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The built-in schema '%s' can't have rules, they could lock out the API itself.", $name));
        }
        if ($definition['mode']->getStrictness() < $builtIn->getMode()->getStrictness()) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The built-in schema '%s' requires at least the mode '%s'.", $name, $builtIn->getMode()->value));
        }
        foreach ($builtIn->getProperties() as $propertyName => $builtInProperty) {
            // an index can be added to every built-in property, unless the built-in definition decides about it
            $clientProperty = array_key_exists('index', $builtInProperty) ? $definition['properties'][$propertyName] ?? null : self::withoutIndex($definition['properties'][$propertyName] ?? []);
            if (array_key_exists($propertyName, $definition['properties']) && !self::isSubset(self::canonicalize($clientProperty ?? []), self::canonicalize($builtInProperty))) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property '%s' of the built-in schema '%s' is defined by the API as %s and can't be changed. Remove it from the definition, or leave out the settings which differ: settings of the built-in definition which are missing are added automatically.", $propertyName, $name, json_encode($builtInProperty, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    /**
     * The built-in definition with the extensions of a stored one, which is how `schema:sync` and the backup load
     * repair a stored node.
     */
    public function applyToStored(SchemaDefinition $builtIn, ?SchemaDefinition $stored): SchemaDefinition
    {
        if (null === $stored) {
            return $builtIn;
        }
        $mode = $stored->getMode()->getStrictness() >= $builtIn->getMode()->getStrictness() ? $stored->getMode() : $builtIn->getMode();

        return $stored->withDefinition($mode, self::mergeProperties($stored->getProperties(), $builtIn->getProperties()), $stored->getFiles(), $stored->getRules(), $stored->getPlacement(), $stored->getIndices());
    }

    /**
     * @param array<array-key, mixed> $property
     *
     * @return array<array-key, mixed>
     */
    private static function withoutIndex(array $property): array
    {
        unset($property['index']);

        return $property;
    }

    /**
     * Whether everything which the client defined is part of the built-in definition, so that the built-in definition
     * can replace it without taking anything away from the client.
     *
     * @param array<array-key, mixed> $definition
     * @param array<array-key, mixed> $builtIn
     */
    private static function isSubset(array $definition, array $builtIn): bool
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($definition as $key => $value) {
            if (!array_key_exists($key, $builtIn)) {
                return false;
            }
            if (is_array($value) && is_array($builtIn[$key])) {
                if (!self::isSubset($value, $builtIn[$key])) {
                    return false;
                }
                continue;
            }
            if ($value !== $builtIn[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sorts the keys of all levels, so that definitions compare equal whatever the order of their keys is.
     *
     * @param array<array-key, mixed> $definition
     *
     * @return array<array-key, mixed>
     */
    private static function canonicalize(array $definition): array
    {
        ksort($definition);
        /** @psalm-suppress MixedAssignment */
        foreach ($definition as $key => $value) {
            if (is_array($value)) {
                $definition[$key] = self::canonicalize($value);
            }
        }

        return $definition;
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function node(string $label, array $properties = []): SchemaDefinition
    {
        return new SchemaDefinition(
            ElementKind::NODE,
            $label,
            [] === $properties ? SchemaMode::AUTO : SchemaMode::PARTIAL,
            $properties,
            builtIn: true,
        );
    }

    /**
     * @param list<string>|null $enum
     *
     * @return array<string, mixed>
     */
    private function property(string $type, bool $required = false, ?string $index = null, PropertyVisibility $visibility = PropertyVisibility::PUBLIC, ?array $enum = null): array
    {
        $definition = ['type' => $type, 'required' => $required];
        if (null !== $enum) {
            $definition['enum'] = $enum;
        }
        if (PropertyVisibility::PUBLIC !== $visibility) {
            $definition['visibility'] = $visibility->value;
        }
        if (null !== $index) {
            $definition['index'] = $index;
        }

        return $definition;
    }
}
