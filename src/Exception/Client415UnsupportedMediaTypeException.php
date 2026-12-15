<?php

declare(strict_types=1);

namespace App\Exception;

use Throwable;

class Client415UnsupportedMediaTypeException extends ProblemJsonException
{
    /**
     * @param array<string, mixed> $additionalProperties
     */
    public function __construct(
        string $type,
        string $title = 'Unsupported Media Type',
        int $status = 415,
        string $detail = 'The content of the request is in a format which is not supported by the target resource.',
        ?string $instance = null,
        ?Throwable $previous = null,
        array $additionalProperties = [],
    ) {
        parent::__construct($type, $title, $status, $detail, $instance, $previous, $additionalProperties);
    }
}
