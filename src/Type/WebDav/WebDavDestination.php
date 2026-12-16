<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * The headers of a `MOVE` or `COPY` request.
 */
final readonly class WebDavDestination
{
    /**
     * @param string      $path  internal, still percent-encoded path, `<root uuid>/<segment>/…`
     * @param string|null $depth lower case value of the header `Depth`
     */
    public function __construct(
        public string $path,
        public bool $overwrite,
        public ?string $depth,
    ) {
    }
}
