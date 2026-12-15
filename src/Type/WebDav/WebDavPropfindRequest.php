<?php

declare(strict_types=1);

namespace App\Type\WebDav;

final readonly class WebDavPropfindRequest
{
    /**
     * @param list<WebDavPropertyName> $properties the requested properties; for `allprop` the optional `include` list
     */
    public function __construct(
        public WebDavPropfindMode $mode,
        public array $properties = [],
    ) {
    }
}
