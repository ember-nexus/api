<?php

declare(strict_types=1);

namespace App\Type\Schema;

use App\Contract\NodeElementInterface;
use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\Uuid;
use ArrayObject;
use InvalidArgumentException;
use stdClass;

/**
 * The schema of one node label or relation type, as stored in its `Schema` node.
 *
 * `properties` maps property names to their definition, `{type: string, required: bool}` (list items: `{type: string, nullable: bool}`) plus
 * `properties` (the nested definitions) for objects and `items` (the definition of the elements) for lists. `files`
 * holds the optional file settings of the type, `{enabled?: bool, maxSize?: int, mimeTypes?: list<string>}`. `rules` is a
 * list of `{name: string, expression: string, description?: string}`, Expr rules which every write has to satisfy.
 * `indices` holds raw indices of databases which span several properties, `{neo4j?: list<{name, type, properties, options?}>}`.
 *
 * @psalm-type PropertyDefinition = array{type: string, required?: bool, nullable?: bool, properties?: array<string, mixed>, items?: array<string, mixed>}
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArgument
 */
final class SchemaDefinition
{
    public const string LABEL = 'Schema';

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, mixed>|null           $files
     * @param list<array<string, string>>         $rules
     * @param array<string, mixed>|null           $placement  the placement settings of the type, `{roles?: {role: backend}, search?: bool}`
     * @param array<string, mixed>|null           $indices    raw indices of the databases, `{neo4j?: list<array<string, mixed>>}`
     */
    public function __construct(
        private ElementKind $kind,
        private string $name,
        private SchemaMode $mode = SchemaMode::AUTO,
        private array $properties = [],
        private ?array $files = null,
        private int $version = 1,
        private bool $builtIn = false,
        private ?Uuid $id = null,
        private array $rules = [],
        private ?array $placement = null,
        private ?array $indices = null,
    ) {
    }

    public function getKind(): ElementKind
    {
        return $this->kind;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMode(): SchemaMode
    {
        return $this->mode;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFiles(): ?array
    {
        return $this->files;
    }

    /**
     * @return list<array<string, string>>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPlacement(): ?array
    {
        return $this->placement;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getIndices(): ?array
    {
        return $this->indices;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function isBuiltIn(): bool
    {
        return $this->builtIn;
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function withId(Uuid $id): self
    {
        $clone = clone $this;
        $clone->id = $id;

        return $clone;
    }

    public function withVersion(int $version): self
    {
        $clone = clone $this;
        $clone->version = $version;

        return $clone;
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, mixed>|null           $files
     * @param list<array<string, string>>         $rules
     * @param array<string, mixed>|null           $placement
     * @param array<string, mixed>|null           $indices
     */
    public function withDefinition(SchemaMode $mode, array $properties, ?array $files, array $rules = [], ?array $placement = null, ?array $indices = null): self
    {
        $clone = clone $this;
        $clone->mode = $mode;
        $clone->properties = $properties;
        $clone->files = $files;
        $clone->rules = $rules;
        $clone->placement = null === $placement || [] === $placement ? null : $placement;
        $clone->indices = null === $indices || [] === $indices ? null : $indices;

        return $clone;
    }

    /**
     * The part of the schema which clients write.
     *
     * `indices` is only part of it if the schema defines raw indices.
     *
     * @return array{mode: string, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules: list<array<string, string>>, placement: array<string, mixed>|null, indices?: array<string, mixed>}
     */
    public function getDefinitionAsArray(): array
    {
        $definition = [
            'mode' => $this->mode->value,
            'properties' => $this->properties,
            'files' => $this->files,
            'rules' => $this->rules,
            'placement' => $this->placement,
        ];
        if (null !== $this->indices) {
            $definition['indices'] = $this->indices;
        }

        return $definition;
    }

    /**
     * @return array<string, mixed> the properties of the `Schema` node, `null` removes a property
     */
    public function toNodeProperties(): array
    {
        return [
            'name' => $this->name,
            'kind' => $this->kind->value,
            'mode' => $this->mode->value,
            'version' => $this->version,
            'builtIn' => $this->builtIn,
            'properties' => self::markObjects($this->properties),
            'files' => $this->files,
            'rules' => $this->rules,
            'placement' => $this->placement,
            'indices' => $this->indices,
        ];
    }

    public function toNodeElement(): NodeElement
    {
        $node = new NodeElement();
        $node->setLabel(self::LABEL);
        if (null !== $this->id) {
            $node->setId($this->id);
        }
        $node->addProperties($this->toNodeProperties());

        return $node;
    }

    public static function fromNodeElement(NodeElementInterface $node): self
    {
        $get = static fn (string $property): mixed => $node->hasProperty($property) ? $node->getProperty($property) : null;
        $name = $get('name');
        $kind = ElementKind::tryFrom(MixedHelper::toString($get('kind')));
        $mode = SchemaMode::tryFrom(MixedHelper::toString($get('mode')));
        if (!is_string($name) || null === $kind || null === $mode) {
            throw new InvalidArgumentException('The Schema node does not have a valid name, kind and mode.');
        }
        $properties = self::toPlainArray($get('properties'));
        $files = self::toPlainArray($get('files'));
        $rules = self::toPlainArray($get('rules'));
        $version = $get('version');

        /** @var array<string, array<string, mixed>> $properties */
        $properties = is_array($properties) ? $properties : [];

        return new self(
            $kind,
            $name,
            $mode,
            $properties,
            self::normalizeFiles($files),
            is_int($version) ? $version : 1,
            true === $get('builtIn'),
            $node->getId(),
            self::normalizeRules($rules),
            self::normalizeFiles(self::toPlainArray($get('placement'))),
            self::normalizeFiles(self::toPlainArray($get('indices'))),
        );
    }

    /**
     * The maps of a definition are objects, also if they are empty (`{}`): the stored node and the responses keep that.
     *
     * @param array<string, array<string, mixed>> $properties
     *
     * @return array<string, mixed>|stdClass
     */
    private static function markObjects(array $properties): array|stdClass
    {
        foreach ($properties as $name => $definition) {
            $properties[$name] = self::markDefinition($definition);
        }

        /** @var array<string, mixed>|stdClass $map */
        $map = JsonObjectHelper::mapOrEmptyObject($properties);

        return $map;
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    private static function markDefinition(array $definition): array
    {
        if (is_array($definition['properties'] ?? null)) {
            /** @var array<string, array<string, mixed>> $nested */
            $nested = $definition['properties'];
            $definition['properties'] = self::markObjects($nested);
        }
        if (is_array($definition['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $definition['items'];
            $definition['items'] = self::markDefinition($items);
        }
        if (is_array($definition['additionalProperties'] ?? null)) {
            /** @var array<string, mixed> $additional */
            $additional = $definition['additionalProperties'];
            $definition['additionalProperties'] = JsonObjectHelper::mapOrEmptyObject(self::markDefinition($additional));
        }

        return $definition;
    }

    /**
     * MongoDB returns nested objects as documents, which don't compare to the arrays of a definition and can't be
     * `===` compared; the definition only works with plain arrays.
     */
    private static function toPlainArray(mixed $value): mixed
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        } elseif ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $key => $item) {
            $value[$key] = self::toPlainArray($item);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [...$this->toNodeProperties(), 'id' => $this->id?->toString()];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromCacheArray(array $data): self
    {
        $kind = ElementKind::tryFrom(MixedHelper::toString($data['kind'] ?? ''));
        $mode = SchemaMode::tryFrom(MixedHelper::toString($data['mode'] ?? ''));
        if (!is_string($data['name'] ?? null) || null === $kind || null === $mode) {
            throw new InvalidArgumentException('The cached schema is invalid.');
        }
        /** @var array<string, array<string, mixed>> $properties */
        $properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
        $files = self::normalizeFiles($data['files'] ?? null);

        return new self(
            $kind,
            $data['name'],
            $mode,
            $properties,
            $files,
            is_int($data['version'] ?? null) ? $data['version'] : 1,
            true === ($data['builtIn'] ?? false),
            is_string($data['id'] ?? null) ? Uuid::fromString($data['id']) : null,
            self::normalizeRules($data['rules'] ?? null),
            self::normalizeFiles($data['placement'] ?? null),
            self::normalizeFiles($data['indices'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function normalizeFiles(mixed $files): ?array
    {
        if (!is_array($files) || [] === $files) {
            return null;
        }

        /** @var array<string, mixed> $files */
        return $files;
    }

    /**
     * @return list<array<string, string>>
     */
    private static function normalizeRules(mixed $rules): array
    {
        if (!is_array($rules)) {
            return [];
        }
        /** @var list<array<string, string>> $list */
        $list = array_values(array_filter($rules, static fn (mixed $rule): bool => is_array($rule)));

        return $list;
    }
}
