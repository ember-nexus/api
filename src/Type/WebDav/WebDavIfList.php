<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * One list of the header `If`, `(…)`: it is true if all of its conditions are true for its resource.
 */
final readonly class WebDavIfList
{
    /**
     * @param string|null             $resource   URL of the tag in front of the list, null for the URL of the request
     * @param list<WebDavIfCondition> $conditions
     */
    public function __construct(
        public ?string $resource,
        public array $conditions,
    ) {
    }
}
