<?php

declare(strict_types=1);

namespace App\Contract;

/**
 * Decides which databases store which property of an element. Elements are split into one fragment per database when
 * they are written, see the fragmentize events; the split by the kind of value (small scalars in the graph database,
 * large or structured values in the document database) is the default of the listeners, this resolver holds the
 * decisions which depend on the property itself.
 */
interface PropertyPlacementResolverInterface
{
    /**
     * Whether the property of an element is part of its search document.
     *
     * @param string|null $typeName the label of a node or the type of a relation
     */
    public function isIncludedInSearch(?string $typeName, string $property): bool;
}
