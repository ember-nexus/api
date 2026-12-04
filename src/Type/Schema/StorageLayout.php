<?php

declare(strict_types=1);

namespace App\Type\Schema;

use DateTimeInterface;

/**
 * Where the properties of one type are stored, resolved from the schema of the type and the `default` schema.
 *
 * - the setting `storage` of a property wins,
 * - then the roles of the `placement` of the type,
 * - then the roles of the `placement` of the `default` schema,
 * - then the built-in rules, see {@see PropertyRole::getDefaultBackend()}.
 *
 * The settings only apply to properties which the schema defines, everything else follows the built-in rules, and
 * they do not apply to built-in types: the API itself depends on where e.g. the properties of users are stored.
 */
final class StorageLayout
{
    /**
     * Strings which are longer are stored in MongoDB, unless the schema decides where the property is stored.
     */
    public const int LONG_STRING_LENGTH = 1024;

    /**
     * @param array<string, array<string, mixed>> $definitions the top-level property definitions of the schema, empty if there are no settings to apply
     * @param array<string, string>               $roles       role => neutral name of the database (graph or document)
     */
    public function __construct(
        private array $definitions = [],
        private array $roles = [],
        private bool $search = true,
    ) {
    }

    /**
     * @return array<string, mixed>|null the definition of the property, null if the schema does not define it
     */
    public function getDefinition(string $property): ?array
    {
        return $this->definitions[$property] ?? null;
    }

    /**
     * The layout of a type, resolved from its schema and the `placement` of the `default` schema.
     *
     * @param array<string, mixed>|null $defaultPlacement the placement of the `default` schema
     *
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     */
    public static function fromSchema(?SchemaDefinition $schema, ?array $defaultPlacement): self
    {
        if ($schema?->isBuiltIn()) {
            return new self();
        }
        $default = $defaultPlacement ?? [];
        $own = $schema?->getPlacement() ?? [];
        /** @var array<string, string> $defaultRoles */
        $defaultRoles = is_array($default['roles'] ?? null) ? $default['roles'] : [];
        /** @var array<string, string> $ownRoles */
        $ownRoles = is_array($own['roles'] ?? null) ? $own['roles'] : [];
        $roles = [...$defaultRoles, ...$ownRoles];
        ksort($roles);
        $search = is_bool($own['search'] ?? null) ? $own['search'] : (is_bool($default['search'] ?? null) ? $default['search'] : true);

        return new self($schema?->getProperties() ?? [], $roles, $search);
    }

    /**
     * @return array<string, string> role => neutral name of the database, for the properties without own `storage`
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    /**
     * The roles which change where values are stored: a role which names the database where its values are stored by
     * default anyway is left out. The scalar role is always kept, it also decides about long strings.
     *
     * @return array<string, string>
     */
    public function getEffectiveRoles(): array
    {
        return array_filter(
            $this->roles,
            static fn (string $backend, string $role): bool => PropertyRole::SCALAR->value === $role || StorageBackend::fromRoleName($backend) !== PropertyRole::tryFrom($role)?->getDefaultBackend(),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Whether properties without own `search` setting are sent to the search.
     */
    public function isSearchedByDefault(): bool
    {
        return $this->search;
    }

    /**
     * @param mixed $value the value which is written, it decides for properties which the schema does not define
     */
    public function getPlacement(string $property, mixed $value): PropertyPlacement
    {
        $definition = $this->definitions[$property] ?? null;
        if (null === $definition) {
            return new PropertyPlacement($this->getBackendOfUndefinedValue($value), $this->search, false);
        }

        return $this->getPlacementOfDefinition($definition, $value);
    }

    /**
     * The placement which a property with the definition gets in this layout, whether the schema defines it or not.
     *
     * @param array<string, mixed> $definition
     *
     * @psalm-suppress MixedArgument
     */
    public function getPlacementOfDefinition(array $definition, mixed $value = null): PropertyPlacement
    {
        $type = SchemaPropertyType::tryFrom(is_string($definition['type'] ?? null) ? $definition['type'] : '') ?? SchemaPropertyType::STRING;
        $role = PropertyRole::fromPropertyType($type);
        $configured = StorageBackend::fromRoleName(is_string($definition['storage'] ?? null) ? $definition['storage'] : $this->roles[$role->value] ?? '');
        $storage = $configured ?? $role->getDefaultBackend();
        if (null === $configured && is_string($value) && strlen($value) > self::LONG_STRING_LENGTH && StorageBackend::NEO4J === $storage) {
            $storage = StorageBackend::MONGODB;
        }
        $search = is_bool($definition['search'] ?? null) ? (bool) $definition['search'] : $this->search;

        return new PropertyPlacement($storage, $search, null !== $configured);
    }

    /**
     * Properties which the schema does not define get their placement role from the value: objects and lists are
     * `structured`, everything else `scalar` (geometries and vectors can't be told apart from them without a definition).
     * Configured placement roles apply to them as well, as long as the database can store the role.
     */
    private function getBackendOfUndefinedValue(mixed $value): StorageBackend
    {
        $isStructured = is_array($value) || (is_object($value) && !$value instanceof DateTimeInterface && !str_starts_with($value::class, 'Laudis\\'));
        $role = $isStructured ? PropertyRole::STRUCTURED : PropertyRole::SCALAR;
        $configured = StorageBackend::fromRoleName($this->roles[$role->value] ?? '');
        if (null !== $configured && $role->isSupportedBy($configured)) {
            return $configured;
        }
        if ($isStructured || (is_string($value) && strlen($value) > self::LONG_STRING_LENGTH)) {
            return StorageBackend::MONGODB;
        }

        return StorageBackend::NEO4J;
    }
}
