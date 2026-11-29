<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Type\AccessType;
use App\Type\Uuid;

/**
 * Decides how a missing access is answered: elements which do not exist from the user's perspective are answered with
 * `404`, so their existence is not revealed. An element the user can read (for relations: read both nodes) exists for
 * them, so if they may not change or delete it, the answer is `403`.
 */
class ElementAccessGuardService
{
    public function __construct(
        private AccessChecker $accessChecker,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @throws Client403ForbiddenException
     * @throws Client404NotFoundException
     */
    public function assertHasAccessToElement(Uuid $userId, Uuid $elementId, AccessType $accessType): void
    {
        if ($this->accessChecker->hasAccessToElement($userId, $elementId, $accessType)) {
            return;
        }
        if (AccessType::READ !== $accessType && $this->isVisibleElement($userId, $elementId)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate();
        }
        throw $this->client404NotFoundExceptionFactory->createFromTemplate();
    }

    private function isVisibleElement(Uuid $userId, Uuid $elementId): bool
    {
        return $this->accessChecker->hasAccessToElement($userId, $elementId, AccessType::READ);
    }
}
