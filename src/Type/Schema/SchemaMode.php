<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * How much of the properties of a type is defined by its schema: nothing (`auto`, the behaviour of all types without
 * explicit definition), some properties (`partial`, other properties are free), or all of them (`strict`).
 */
enum SchemaMode: string
{
    case AUTO = 'auto';
    case PARTIAL = 'partial';
    case STRICT = 'strict';

    /**
     * The higher the strictness, the more of the properties is defined.
     */
    public function getStrictness(): int
    {
        return match ($this) {
            self::AUTO => 0,
            self::PARTIAL => 1,
            self::STRICT => 2,
        };
    }
}
