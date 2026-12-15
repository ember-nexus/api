<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * One instruction of a PROPPATCH request: set or remove a property.
 */
final readonly class WebDavPropertyUpdate
{
    public function __construct(
        public WebDavPropertyName $property,
        public bool $isSet,
    ) {
    }
}
