<?php

declare(strict_types=1);

namespace App\Type\Response;

/**
 * Error responses (4xx and 5xx) are never stored by caches, `private` is kept for those which ignore `no-store`. The web
 * server sets the same header on the errors it creates itself, see `problem_json_headers` in the Caddyfiles.
 */
class ProblemJsonResponse extends JsonResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(mixed $data = null, int $status = 500, array $headers = [], bool $json = false)
    {
        parent::__construct(
            $data,
            $status,
            [
                'Content-Type' => 'application/problem+json; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                ...$headers,
            ],
            $json
        );
    }
}
