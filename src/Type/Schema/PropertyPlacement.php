<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * Where a property is stored and whether it is part of the search documents.
 */
final readonly class PropertyPlacement
{
    /**
     * @param bool $configured whether a schema decided this placement, the built-in rules of the API apply otherwise
     */
    public function __construct(
        public StorageBackend $storage,
        public bool $search,
        public bool $configured,
    ) {
    }
}
