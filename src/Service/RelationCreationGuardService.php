<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Service\Lock\ElementLockGuardService;
use App\Type\AccessType;
use App\Type\Uuid;

/**
 * Decides whether a user may create a relation between two existing nodes, shared by `POST /` and its bulk variant.
 */
class RelationCreationGuardService
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementTypeService $elementTypeService,
        private ElementAccessGuardService $elementAccessGuardService,
        private AccessChecker $accessChecker,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
        private ManagedNodeAccessService $managedNodeAccessService,
        private ElementLockGuardService $elementLockGuardService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @param bool $checkLock false if the caller checks the lock of the start node itself, see getFolderToCheck()
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
     */
    public function assertMayCreate(Uuid $userId, string $type, ?Uuid $startId, ?Uuid $endId, bool $checkLock = true): void
    {
        if (null !== $startId) {
            $this->assertElementExists($startId);
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $startId, $this->accessGrantingRelationGuardService->getRequiredAccessTypeOnStartNode($type));
            $label = $this->elementTypeService->resolveNodeLabel($startId);
            if (null === $label) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('start', 'id of a node', 'id of a relation');
            }
            $folderId = $checkLock ? $this->getFolderToCheck($type, $startId) : null;
            if (null !== $folderId) {
                $this->elementLockGuardService->assertNotLocked($folderId);
            }
        }

        if (null === $endId) {
            return;
        }
        $this->assertElementExists($endId);
        if (!$this->accessChecker->hasAccessToElement($userId, $endId, AccessType::READ) && !$this->managedNodeAccessService->holdsCapabilityOverNode($endId)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        if (null === $this->elementTypeService->resolveNodeLabel($endId)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('end', 'id of a node', 'id of a relation');
        }

        $this->accessGrantingRelationGuardService->assertMayCreate($userId, $type, $endId, $startId);
    }

    /**
     * An `OWNS` relation adds a member to the start node, which a locked folder does not accept.
     *
     * @return Uuid|null the start node, if it must not be locked
     */
    public function getFolderToCheck(string $type, ?Uuid $startId): ?Uuid
    {
        if ('OWNS' !== $type || null === $startId) {
            return null;
        }

        return in_array($this->elementTypeService->resolveNodeLabel($startId), ['File', 'Folder'], true) ? $startId : null;
    }

    private function assertElementExists(Uuid $elementId): void
    {
        if (!$this->elementManager->elementExists($elementId)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
    }
}
