<?php

declare(strict_types=1);

namespace App\Type\Response;

use Symfony\Component\HttpFoundation\JsonResponse as SymfonyJsonResponse;

class JsonResponse extends SymfonyJsonResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(mixed $data = null, int $status = 200, array $headers = [], bool $json = false)
    {
        $this->charset = 'UTF-8';
        // floats stay floats, also when they are whole numbers (e.g. a score of 1.0), so that the type of a value does
        // not depend on its value
        $this->encodingOptions = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        parent::__construct(
            $data,
            $status,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                ...$headers,
            ],
            $json
        );
    }
}
