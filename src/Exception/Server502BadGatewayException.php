<?php

declare(strict_types=1);

namespace App\Exception;

use Throwable;

class Server502BadGatewayException extends ProblemJsonException
{
    /**
     * @param array<string, mixed> $additionalProperties
     */
    public function __construct(
        string $type,
        string $title = 'Bad Gateway',
        int $status = 502,
        string $detail = 'The request refers to another server, which this server does not forward requests to.',
        ?string $instance = null,
        ?Throwable $previous = null,
        array $additionalProperties = [],
    ) {
        parent::__construct($type, $title, $status, $detail, $instance, $previous, $additionalProperties);
    }
}
