<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * Declares the headers which a browser must be allowed to send to, and read from, an endpoint, in addition to the
 * headers every endpoint uses, see CorsService. Only list headers which the endpoint really reads or sends; the
 * headers of endpoints with {@see EndpointSupportsEtag} (`If-Match`, `If-None-Match`, `ETag`) are added automatically.
 */
#[Attribute(Attribute::TARGET_METHOD)]
readonly class EndpointCorsHeaders
{
    /**
     * @param list<string> $requestHeaders headers sent by the client, listed in `Access-Control-Allow-Headers`
     * @param list<string> $exposedHeaders headers sent by the server, listed in `Access-Control-Expose-Headers`
     */
    public function __construct(
        private array $requestHeaders = [],
        private array $exposedHeaders = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function getRequestHeaders(): array
    {
        return $this->requestHeaders;
    }

    /**
     * @return list<string>
     */
    public function getExposedHeaders(): array
    {
        return $this->exposedHeaders;
    }
}
