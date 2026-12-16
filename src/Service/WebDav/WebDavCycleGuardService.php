<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AccessChecker;
use App\Type\Uuid;
use Psr\Log\LoggerInterface;

/**
 * Refuses to move or copy an element to or below itself.
 */
class WebDavCycleGuardService
{
    public function __construct(
        private AccessChecker $accessChecker,
        private LoggerInterface $logger,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    /**
     * @param list<string> $path ids of the chain of `OWNS` relations which would be violated
     */
    public function refuse(array $path, string $method, string $verb, Uuid $userId): never
    {
        $chain = implode(' -> ', $path);
        $this->logger->warning(sprintf('WebDAV: a %s was refused, it would have created a cycle of OWNS relations along %s.', $method, $chain), [
            'sourceId' => $path[0] ?? null,
            'userId' => $userId->toString(),
        ]);
        $detail = sprintf("The destination is at or below the source, an element can't be %s into itself.", $verb);
        $ids = array_map(Uuid::fromString(...), $path);
        if (count($this->accessChecker->checkUserAccessToMultipleElements($userId, $ids)) === count($ids)) {
            $detail .= sprintf(' Chain of OWNS relations: %s.', $chain);
        }
        throw $this->client409ConflictExceptionFactory->createFromDetail($detail);
    }
}
