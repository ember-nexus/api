<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * A JWT was not accepted. The reason is meant for logs, clients are only told that the authorization failed.
 */
class InvalidJwtException extends RuntimeException
{
}
