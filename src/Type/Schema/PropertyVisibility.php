<?php

declare(strict_types=1);

namespace App\Type\Schema;

use App\Helper\MixedHelper;

/**
 * Whether the value of a property is part of the responses of the API. It is about the relevance of the value for
 * clients, not about access: who may read an element is decided by the graph.
 */
enum PropertyVisibility: string
{
    /** part of responses, rules and the search, the default */
    case PUBLIC = 'public';
    /** not part of element responses, rules and the search see it, e.g. embeddings */
    case HIDDEN = 'hidden';
    /** never part of responses and not visible to rules, reserved for the built-in schemas of the API */
    case INTERNAL = 'internal';

    /**
     * The visibility of a property definition, the default of its type if the definition does not set one.
     *
     * @param array<array-key, mixed> $definition
     *
     * @psalm-suppress MixedAssignment
     */
    public static function fromDefinition(array $definition): self
    {
        $raw = $definition['visibility'] ?? null;
        $explicit = is_string($raw) ? self::tryFrom($raw) : null;
        if (null !== $explicit) {
            return $explicit;
        }

        return SchemaPropertyType::VECTOR === SchemaPropertyType::tryFrom(MixedHelper::toString($definition['type'] ?? '')) ? self::HIDDEN : self::PUBLIC;
    }
}
