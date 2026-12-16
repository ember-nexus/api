<?php

declare(strict_types=1);

namespace App\Type\Response;

/**
 * The request is valid and its work has been queued.
 */
class AcceptedResponse extends CreatedResponse
{
    public function __construct(?string $location = null)
    {
        parent::__construct($location, self::HTTP_ACCEPTED);
    }
}
