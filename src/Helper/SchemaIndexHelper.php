<?php

declare(strict_types=1);

namespace App\Helper;

use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\StorageBackend;

/**
 * Resolves the `index` setting of a property definition. The setting names one intent (`"index": "exact"`) or a list of
 * intents, a property can have several indices (`"index": ["exact", "fulltext"]`). Every database which provides the
 * intent applies it. An object sets the intents per database, where `default` is for all databases without an entry,
 * and `false` disables the indices (`"index": {"default": "exact", "neo4j": false}`).
 *
 * Intents which do not name a database are provided by the database which stores the value, see
 * {@see SchemaIndexIntent::getDefaultTargets()}: Neo4j or MongoDB for top-level properties, MongoDB for nested ones.
 */
final class SchemaIndexHelper
{
    public const string DEFAULT_KEY = 'default';

    /**
     * The intents which the setting asks of the database, without duplicates.
     *
     * @param array<array-key, mixed> $definition
     * @param StorageBackend|null     $primary    the database which stores the value, null if it is not known
     *
     * @return list<SchemaIndexIntent>
     *
     * @psalm-suppress MixedAssignment
     */
    public static function resolve(array $definition, string $target, ?StorageBackend $primary = null): array
    {
        $setting = $definition['index'] ?? null;
        if (is_array($setting) && !array_is_list($setting)) {
            if (array_key_exists($target, $setting)) {
                return self::toIntents($setting[$target], null, $primary);
            }

            return self::toIntents($setting[self::DEFAULT_KEY] ?? null, $target, $primary);
        }

        return self::toIntents($setting, $target, $primary);
    }

    /**
     * @param string|null $defaultsOfTarget if given, only the intents which the database provides without being named
     *
     * @return list<SchemaIndexIntent>
     */
    private static function toIntents(mixed $value, ?string $defaultsOfTarget, ?StorageBackend $primary): array
    {
        $values = is_array($value) ? $value : [$value];
        $intents = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($values as $item) {
            $intent = is_string($item) ? SchemaIndexIntent::tryFrom($item) : null;
            if (null === $intent || in_array($intent, $intents, true)) {
                continue;
            }
            if (null !== $defaultsOfTarget && !in_array($defaultsOfTarget, $intent->getDefaultTargets($primary), true)) {
                continue;
            }
            $intents[] = $intent;
        }

        return $intents;
    }
}
