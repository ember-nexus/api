<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Type\ExternalId;
use App\Type\Uuid;

/**
 * Fields of requests which refer to an element, e.g. `start` and `end`, accept its UUID and its external id.
 */
class ElementReferenceService
{
    public function __construct(
        private ExternalIdParser $externalIdParser,
        private ExternalIdService $externalIdService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public function getFromBody(string $key, array $body): Uuid
    {
        $reference = $this->externalIdParser->parseReference($body[$key] ?? null, $key);
        if ($reference instanceof ExternalId) {
            return $this->externalIdService->resolve($reference) ?? throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $reference;
    }
}
