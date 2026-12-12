<?php

declare(strict_types=1);

namespace App\Type\WebDav;

final readonly class WebDavListingEntry
{
    public function __construct(
        public string $path,
        public string $segment,
        public WebDavNode $node,
        public WebDavNodeKind $kind,
    ) {
    }
}
