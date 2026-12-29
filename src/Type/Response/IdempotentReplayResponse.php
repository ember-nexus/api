<?php

declare(strict_types=1);

namespace App\Type\Response;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The stored response of a request which was sent again with the same `Idempotency-Key`.
 */
class IdempotentReplayResponse extends Response
{
    public const string HEADER_NAME = 'Idempotent-Replayed';

    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(string $content, int $status, array $headers)
    {
        $this->charset = 'UTF-8';
        parent::__construct($content, $status, [...$headers, self::HEADER_NAME => 'true']);
    }

    public function prepare(Request $request): static
    {
        $hasContentType = $this->headers->has('Content-Type');
        parent::prepare($request);
        // the original response had none, Symfony would add one
        if (!$hasContentType) {
            $this->headers->remove('Content-Type');
        }

        return $this;
    }
}
