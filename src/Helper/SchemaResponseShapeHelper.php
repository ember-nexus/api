<?php

declare(strict_types=1);

namespace App\Helper;

use ArrayObject;
use stdClass;

/**
 * Gives the schema related nodes one canonical shape in responses, so that clients only have to parse one form and
 * revisions only differ where the definition changed:
 *
 * - `Schema`: identity (`name`, `kind`, `builtIn`, `version`) first, then the definition (`mode`, `properties`,
 *   `files`, `rules`, `placement`, `indices`), every key always present (`null`, `[]` or `{}` if not set),
 * - `SchemaRevision`: the same for the definitions `_before` and `_after`, `_before` is `null` for the first revision,
 * - `index` of properties is always a list of intents, also inside the per-database form.
 *
 * Nodes can not store `null` (it removes a property), therefore the keys are added here and not stored. The default
 * properties (`createdAt`, ...) are moved to the end afterwards, see {@see \App\Service\ElementToRawService}.
 *
 * @psalm-suppress MixedAssignment
 */
final class SchemaResponseShapeHelper
{
    public const string SCHEMA = 'Schema';
    public const string SCHEMA_REVISION = 'SchemaRevision';

    private const array SCHEMA_IDENTITY_KEYS = ['name', 'kind', 'builtIn', 'version'];
    private const array REVISION_KEYS = ['schemaName', 'kind', 'schemaVersion', 'action', 'changes'];

    /**
     * @param array<string, mixed> $data the `data` of the response of an element of the type
     *
     * @return array<string, mixed>
     */
    public static function shape(string $type, array $data): array
    {
        return match ($type) {
            self::SCHEMA => self::shapeSchema($data),
            self::SCHEMA_REVISION => self::shapeRevision($data),
            default => $data,
        };
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function shapeSchema(array $data): array
    {
        $shaped = [];
        foreach (self::SCHEMA_IDENTITY_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                $shaped[$key] = $data[$key];
            }
        }
        $shaped = [...$shaped, ...self::canonicalDefinition($data)];

        return [...$shaped, ...array_diff_key($data, $shaped)];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function shapeRevision(array $data): array
    {
        $shaped = [];
        foreach (self::REVISION_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                $shaped[$key] = $data[$key];
            }
        }
        // the definitions are only part of the full view, see SchemaElementPropertyReturnEventListener
        if (array_key_exists('_after', $data)) {
            $before = self::toArray($data['_before'] ?? null);
            $after = self::toArray($data['_after']);
            $shaped['_before'] = null === $before ? null : self::canonicalDefinition($before);
            $shaped['_after'] = null === $after ? null : self::canonicalDefinition($after);
        }

        return [...$shaped, ...array_diff_key($data, $shaped, ['_before' => true])];
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<string, mixed>
     */
    public static function canonicalDefinition(array $definition): array
    {
        $properties = self::toArray($definition['properties'] ?? null) ?? [];
        $canonicalProperties = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($properties as $name => $property) {
            $property = self::toArray($property);
            $canonicalProperties[(string) $name] = null === $property ? $property : self::canonicalProperty($property);
        }

        return [
            'mode' => $definition['mode'] ?? null,
            'properties' => [] === $canonicalProperties ? new stdClass() : $canonicalProperties,
            'files' => $definition['files'] ?? null,
            'rules' => self::toArray($definition['rules'] ?? null) ?? [],
            'placement' => $definition['placement'] ?? null,
            'indices' => $definition['indices'] ?? null,
        ];
    }

    /**
     * @param array<array-key, mixed> $property
     *
     * @return array<array-key, mixed>
     */
    private static function canonicalProperty(array $property): array
    {
        if (array_key_exists('index', $property)) {
            $property['index'] = self::canonicalIndex($property['index']);
        }
        $nested = self::toArray($property['properties'] ?? null);
        if (null !== $nested) {
            /** @psalm-suppress MixedAssignment */
            foreach ($nested as $name => $child) {
                $child = self::toArray($child);
                if (null !== $child) {
                    $nested[$name] = self::canonicalProperty($child);
                }
            }
            $property['properties'] = $nested;
        }
        foreach (['items', 'additionalProperties'] as $key) {
            $child = self::toArray($property[$key] ?? null);
            if (null !== $child) {
                $property[$key] = self::canonicalProperty($child);
            }
        }

        return $property;
    }

    /**
     * `"exact"` becomes `["exact"]`, also as value of the per-database form (`{"default": "exact", "neo4j": false}`).
     */
    private static function canonicalIndex(mixed $index): mixed
    {
        if (is_string($index)) {
            return [$index];
        }
        $map = self::toArray($index);
        if (null === $map || array_is_list($map)) {
            return $index;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($map as $target => $value) {
            if (is_string($value)) {
                $map[$target] = [$value];
            }
        }

        return $map;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function toArray(mixed $value): ?array
    {
        if ($value instanceof ArrayObject) {
            return $value->getArrayCopy();
        }
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        return is_array($value) ? $value : null;
    }
}
