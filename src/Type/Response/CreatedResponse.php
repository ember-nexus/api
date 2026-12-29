<?php

declare(strict_types=1);

namespace App\Type\Response;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CreatedResponse extends Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        ?string $location = null,
        int $status = self::HTTP_CREATED,
        array $headers = [],
    ) {
        $this->charset = 'UTF-8';
        if (null !== $location) {
            $headers['Location'] = $location;
        }
        // PHP refuses header values with line breaks, so the value of a request cannot add headers
        /** @psalm-suppress TaintedHeader */
        parent::__construct(null, $status, $headers);
    }

    public function prepare(Request $request): static
    {
        parent::prepare($request);
        $this->headers->remove('Content-Type');

        return $this;
    }
}
