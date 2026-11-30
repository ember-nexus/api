<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * The schemas of the types which the API defines itself, e.g. `User`, `Token` or `SavedSearch`.
 *
 * The definitions live in code. Their Schema nodes are written by `schema:sync` and while backups are loaded, and
 * whatever a stored node says about a built-in property, the definition of the code wins whenever a schema is used
 * ({@see getEffectiveDefinition()}) and clients can't save a conflicting definition ({@see assertNoConflicts()}).
 * Everything else of a built-in schema, e.g. additional properties, can be extended by clients.
 */
class BuiltInSchemaProvider
{
    public const string SCHEMA_LABEL = 'Schema';
    public const string SCHEMA_REVISION_LABEL = 'SchemaRevision';
    public const string MIGRATION_LABEL = 'Migration';
    public const string HAS_REVISION_TYPE = 'HAS_REVISION';
    public const string HAS_MIGRATIONS_TYPE = 'HAS_MIGRATIONS';

    /**
     * Node labels which are managed by the schema feature itself. Clients can't create, change or delete them with the
     * generic element endpoints.
     */
    public const array MANAGED_LABELS = [self::SCHEMA_LABEL, self::SCHEMA_REVISION_LABEL, self::MIGRATION_LABEL];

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
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier() => $this->property('keyword'),
            ]),
            $this->node('Token', [
                'capabilities' => [...$this->property('list'), 'items' => $this->property('keyword', required: false, withoutRequired: true)],
            ]),
            $this->node('Upload'),
            $this->node('Group'),
            $this->node('SavedSearch', [
                'query' => $this->property('object'),
            ]),
            $this->node(self::SCHEMA_LABEL, [
                'name' => $this->property('keyword', required: true),
                'kind' => $this->property('keyword', required: true),
                'mode' => $this->property('keyword', required: true),
                'version' => $this->property('integer', required: true),
                'builtIn' => $this->property('boolean', required: true),
                'properties' => $this->property('object'),
                'files' => $this->property('object', nullable: true),
                'rules' => $this->property('list'),
            ]),
            $this->node(self::SCHEMA_REVISION_LABEL, [
                'schemaName' => $this->property('keyword', required: true),
                'kind' => $this->property('keyword', required: true),
                'version' => $this->property('integer', required: true),
                'action' => $this->property('keyword', required: true),
                'changes' => [...$this->property('list', required: true), 'items' => $this->property('keyword', required: false, withoutRequired: true)],
            ]),
            $this->node(self::MIGRATION_LABEL),
            new SchemaDefinition(ElementKind::RELATION, self::HAS_REVISION_TYPE, builtIn: true),
            new SchemaDefinition(ElementKind::RELATION, self::HAS_MIGRATIONS_TYPE, builtIn: true),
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

    /**
     * The definition which applies to elements: the stored one, with the built-in properties of the code on top of it
     * and at least the strictness of the built-in schema.
     */
    public function getEffectiveDefinition(SchemaDefinition $stored): SchemaDefinition
    {
        $builtIn = $this->get($stored->getName());
        if (null === $builtIn || $builtIn->getKind() !== $stored->getKind()) {
            return $stored;
        }
        $mode = $stored->getMode()->getStrictness() >= $builtIn->getMode()->getStrictness() ? $stored->getMode() : $builtIn->getMode();

        return $stored->withDefinition($mode, [...$stored->getProperties(), ...$builtIn->getProperties()], $stored->getFiles());
    }

    /**
     * Clients extend built-in schemas, they don't overrule them: a property of the built-in definition has to stay
     * as it is, and the mode can't be weaker.
     *
     * @param array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules?: list<array<string, string>>} $definition
     *
     * @throws Client400BadContentException
     */
    public function assertNoConflicts(string $name, ElementKind $kind, array $definition): void
    {
        $builtIn = $this->get($name);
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
            if (array_key_exists($propertyName, $definition['properties']) && self::canonicalize($definition['properties'][$propertyName]) !== self::canonicalize($builtInProperty)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property '%s' of the built-in schema '%s' is defined by the API and can't be changed.", $propertyName, $name));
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

        return $stored->withDefinition($mode, [...$stored->getProperties(), ...$builtIn->getProperties()], $stored->getFiles());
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
     * @return array<string, mixed>
     */
    private function property(string $type, bool $required = false, bool $nullable = false, bool $withoutRequired = false): array
    {
        $definition = ['type' => $type, 'required' => $required, 'nullable' => $nullable];
        if ($withoutRequired) {
            unset($definition['required']);
        }

        return $definition;
    }
}
