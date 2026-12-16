<?php

declare(strict_types=1);

namespace App\Type\WebDav;

/**
 * What a `COPY` request is going to do.
 */
final readonly class WebDavCopyPlan
{
    /**
     * @param bool $synchronous whether the whole copy is small enough to be done within the request
     */
    public function __construct(
        public WebDavCopyJob $job,
        public WebDavResolvedPath $destination,
        public bool $synchronous,
    ) {
    }
}
