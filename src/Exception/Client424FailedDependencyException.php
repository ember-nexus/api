<?php

declare(strict_types=1);

namespace App\Exception;

use Throwable;

class Client424FailedDependencyException extends ProblemJsonException
{
    public function __construct(
        string $type,
        string $title = 'Failed Dependency',
        int $status = 424,
        string $detail = 'The request depends on another one which failed.',
        ?string $instance = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($type, $title, $status, $detail, $instance, $previous);
    }
}
