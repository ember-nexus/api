<?php

declare(strict_types=1);

namespace App\Type\WebDav;

final readonly class WebDavProppatchRequest
{
    /**
     * @param non-empty-list<WebDavPropertyUpdate> $updates in the order of the request
     */
    public function __construct(
        public array $updates,
    ) {
    }
}
