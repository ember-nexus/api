<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * One condition of the header `If`: a state token (`<…>`) or an entity tag (`[…]`), possibly negated with `Not`.
 */
final readonly class WebDavIfCondition
{
    public function __construct(
        public bool $isNegated,
        public bool $isEntityTag,
        public string $value,
    ) {
    }
}
