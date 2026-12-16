<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Exception\Client403ForbiddenException;
use App\Exception\Client409ConflictException;
use App\Exception\Client423LockedException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockService;
use App\Service\Lock\ElementLockTreeService;
use App\Type\AccessType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Component\HttpFoundation\Request;

/**
 * `MOVE` and `COPY` with `Overwrite: T` remove a destination first if one side is a folder (RFC 4918, sections 9.8.4 and
 * 9.9.3); a file which replaces a file is handled by the two methods themselves.
 *
 * Elements can have several owners. A destination which others own as well is only removed from the folder of the path,
 * otherwise it is deleted like by a WebDAV `DELETE`, with everything which nobody else owns.
 */
class WebDavOverwriteService
{
    public function __construct(
        private WebDavMoveRepository $repository,
        private WebDavDeletionService $webDavDeletionService,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockGuardService $elementLockGuardService,
        private ElementLockService $elementLockService,
        private ElementLockTreeService $elementLockTreeService,
        private ElementManager $elementManager,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    /**
     * Everything which can refuse the removal is checked here, before anything is changed.
     *
     * @throws Client403ForbiddenException
     * @throws Client409ConflictException
     * @throws Client423LockedException
     */
    public function assertCanBeRemoved(WebDavPathElement $destination, Uuid $parentId, Uuid $sourceId, Uuid $userId, Request $request): void
    {
        $isImplicit = WebDavNodeKind::IMPLICIT_FILE === $destination->kind || WebDavNodeKind::IMPLICIT_FOLDER === $destination->kind;
        if ($isImplicit && $this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Implicit files and folders are read only in WebDAV.');
        }
        if (in_array($destination->id->toString(), $this->elementLockTreeService->getAncestorIds($sourceId), true)) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The source is inside the destination, which would have to be removed first.');
        }
        if ($this->hasOtherOwners($destination->id, $parentId)) {
            foreach ($this->repository->getOwnsRelationIds($parentId, $destination->id) as $relationId) {
                $this->elementAccessGuardService->assertHasAccessToElement($userId, $relationId, AccessType::DELETE);
            }
        } else {
            // such an element keeps its name and its children, so the name would stay taken
            if (WebDavNodeKind::IMPLICIT_FOLDER === $destination->kind) {
                throw $this->client409ConflictExceptionFactory->createFromDetail("An implicit folder can't be replaced, delete its content first.");
            }
            $accessType = WebDavNodeKind::IMPLICIT_FILE === $destination->kind ? AccessType::UPDATE : AccessType::DELETE;
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $destination->id, $accessType);
            $this->webDavDeletionService->assertCanBeDeleted($destination->id, $destination->kind);
        }
        $this->elementLockGuardService->assertCanModify($userId, $destination->id, $request);
        $this->elementLockGuardService->assertCanModify($userId, $parentId, $request);
        if ($destination->kind->isCollection()) {
            $this->elementLockGuardService->assertCanModifyDescendants($userId, $destination->id, $request);
        }
    }

    public function remove(WebDavPathElement $destination, Uuid $parentId): void
    {
        if ($this->hasOtherOwners($destination->id, $parentId)) {
            foreach ($this->repository->getOwnsRelationIds($parentId, $destination->id) as $relationId) {
                $relation = $this->elementManager->getRelation($relationId);
                if (null !== $relation) {
                    $this->elementManager->delete($relation);
                }
            }
            $this->elementManager->flush();

            return;
        }
        $this->webDavDeletionService->delete($destination->id, $destination->kind);
        $this->elementLockService->removeAll($destination->id);
    }

    private function hasOtherOwners(Uuid $elementId, Uuid $parentId): bool
    {
        foreach ($this->repository->getOwnerIds($elementId) as $ownerId) {
            if ($ownerId->toString() !== $parentId->toString()) {
                return true;
            }
        }

        return false;
    }
}
