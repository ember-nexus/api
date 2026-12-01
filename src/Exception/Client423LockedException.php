<?php

declare(strict_types=1);

namespace App\Exception;

use Throwable;

class Client423LockedException extends ProblemJsonException
{
    public function __construct(
        string $type,
        string $title = 'Locked',
        int $status = 423,
        string $detail = 'The resource is locked, try again later.',
        ?string $instance = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($type, $title, $status, $detail, $instance, $previous);
    }
}
