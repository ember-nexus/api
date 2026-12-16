<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Security\AccessChecker;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\DescendantDeletionService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\Lock\ElementLockGuardService;
use App\Type\AccessType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavMoveMode;
use App\Type\WebDav\WebDavMovePlan;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides what a `MOVE` request does and whether it may do it. Nothing is changed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class WebDavMovePlanner
{
    /**
     * The relations of a replaced file are re-created within the request.
     */
    public const int MAX_TAKEN_OVER_RELATIONS = 1000;

    public function __construct(
        private WebDavPathService $webDavPathService,
        private WebDavNameService $webDavNameService,
        private WebDavMoveRepository $repository,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private AccessChecker $accessChecker,
        private ElementAccessGuardService $elementAccessGuardService,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
        private ElementLockGuardService $elementLockGuardService,
        private WebDavTakeoverService $takeoverService,
        private DescendantDeletionService $descendantDeletionService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
    ) {
    }

    /**
     * @param WebDavResolvedPath $sourcePath the resolved path of the request
     */
    public function plan(WebDavResolvedPath $sourcePath, WebDavDestination $destination, Uuid $userId, Request $request): WebDavMovePlan
    {
        $source = $sourcePath->getLastElement();
        if (null === $source) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate("The root of a WebDAV path can't be moved.");
        }
        if ($source->kind->isCollection() && null !== $destination->depth && 'infinity' !== $destination->depth) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Folders can only be moved with the header 'Depth: infinity', which is the default.");
        }

        $plan = $this->resolveDestination($sourcePath, $source, $destination, $userId);
        $this->assertImplicitElementsMayBeChanged($plan);
        $this->assertNoCycle($plan, $userId);
        $this->assertAccess($plan, $userId);
        $this->assertNotLocked($plan, $userId, $request);
        if (WebDavMoveMode::TAKEOVER === $plan->mode && null !== $plan->replaced
            && count($this->repository->getRelationIds($plan->replaced->id, self::MAX_TAKEN_OVER_RELATIONS + 1)) > self::MAX_TAKEN_OVER_RELATIONS) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf('The file at the destination has more than %d relations, it can\'t be replaced by a move.', self::MAX_TAKEN_OVER_RELATIONS));
        }

        return $plan;
    }

    private function resolveDestination(WebDavResolvedPath $sourcePath, WebDavPathElement $source, WebDavDestination $destination, Uuid $userId): WebDavMovePlan
    {
        try {
            $path = $this->webDavPathService->resolvePath($destination->path, $userId, true);
        } catch (Client404NotFoundException) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The parent collection of the destination does not exist.');
        }
        $replaced = $path->isNew() ? null : $path->getLastElement();
        if (!$path->isNew() && null === $replaced) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate("The root of a WebDAV path can't be replaced.");
        }
        $sourceParentId = $sourcePath->getParentIdOfLastElement();
        $targetParentId = $path->isNew() ? $path->getLastId() : $path->getParentIdOfLastElement();

        $mode = WebDavMoveMode::MOVE;
        if (null !== $replaced) {
            $isSource = $replaced->id->toString() === $source->id->toString();
            if ($isSource && $targetParentId->toString() === $sourceParentId->toString()) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Source and destination are the same.');
            }
            if (!$destination->overwrite) {
                throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate("The destination exists already and the header 'Overwrite' is 'F'.");
            }
            if ($isSource) {
                $mode = WebDavMoveMode::UNLINK;
                $replaced = null;
            } else {
                $mode = $this->getOverwriteMode($source, $replaced);
            }
        }

        $newName = match ($mode) {
            WebDavMoveMode::MOVE => $this->getNewName($source, (string) $path->newName),
            WebDavMoveMode::TAKEOVER => $this->getTakenOverName($source, $replaced ?? $source),
            default => null,
        };

        $deletesSource = WebDavMoveMode::BINARY === $mode && $this->isDisposable($source, $sourceParentId);

        return new WebDavMovePlan($mode, $source, $sourceParentId, $targetParentId, $replaced, $newName, $path, $deletesSource);
    }

    /**
     * Whether the file is nothing but its content in one folder, so that it can be deleted once another element has
     * taken that content over.
     */
    private function isDisposable(WebDavPathElement $source, Uuid $sourceParentId): bool
    {
        $ownsRelations = count($this->repository->getOwnsRelationIds($sourceParentId, $source->id));

        return [] === $this->takeoverService->getCustomProperties($this->elementManager->getElementOrFail($source->id))
            && count($this->repository->getRelationIds($source->id, $ownsRelations + 1)) === $ownsRelations
            && 1 >= count($this->repository->getOwnerIds($source->id));
    }

    private function getOverwriteMode(WebDavPathElement $source, WebDavPathElement $replaced): WebDavMoveMode
    {
        if ($source->kind->isCollection() || $replaced->kind->isCollection()) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("Folders can't replace or be replaced by a move, delete the destination first.");
        }
        if (WebDavNodeKind::FILE !== $source->kind) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("Implicit files can't replace other elements.");
        }
        if (WebDavNodeKind::FILE === $replaced->kind) {
            return WebDavMoveMode::TAKEOVER;
        }
        if (!$this->elementService->hasFile($this->elementManager->getElementOrFail($source->id))) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("The element has no file, it can't replace the file of the destination.");
        }

        return WebDavMoveMode::BINARY;
    }

    /**
     * The name of the element for a destination which does not exist yet; null if it keeps its name. Segments which the
     * tree generated, e.g. `report (1a2b3c4d).txt`, do not become the name of the element.
     */
    private function getNewName(WebDavPathElement $source, string $segment): ?string
    {
        if ($segment === $source->segment || $segment === $source->requestedSegment) {
            return null;
        }
        $suffixed = $this->webDavNameService->parseSuffixedSegment($segment);
        if (null !== $suffixed) {
            $id = $source->id->toString();
            if ($suffixed['full'] ? $suffixed['fragment'] === $id : str_ends_with($id, $suffixed['fragment'])) {
                $segment = $suffixed['name'];
            }
        }

        return $segment === $this->getName($source->id) ? null : $segment;
    }

    private function getTakenOverName(WebDavPathElement $source, WebDavPathElement $replaced): ?string
    {
        $name = $this->getName($replaced->id);
        if (null === $name || '' === $name) {
            $name = $replaced->segment;
        }

        return $name === $this->getName($source->id) ? null : $name;
    }

    private function getName(Uuid $elementId): ?string
    {
        $element = $this->elementManager->getElementOrFail($elementId);
        /** @psalm-suppress MixedAssignment */
        $name = $element->hasProperty('name') ? $element->getProperty('name') : null;

        return is_string($name) ? $name : null;
    }

    private function assertImplicitElementsMayBeChanged(WebDavMovePlan $plan): void
    {
        if (!$this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly()) {
            return;
        }
        foreach ([$plan->source, $plan->replaced] as $element) {
            if (WebDavNodeKind::IMPLICIT_FILE === $element?->kind || WebDavNodeKind::IMPLICIT_FOLDER === $element?->kind) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Implicit files and folders are read only in WebDAV.');
            }
        }
    }

    /**
     * An element must not be moved below itself, by any chain of `OWNS` relations and not only by the requested path:
     * it would be part of a loop, which may not be owned by anybody anymore.
     */
    private function assertNoCycle(WebDavMovePlan $plan, Uuid $userId): void
    {
        $path = null;
        if ($plan->changesParent()) {
            $path = $this->repository->findOwnershipPath($plan->source->id, $plan->targetParentId);
        }
        if (null === $path && WebDavMoveMode::TAKEOVER === $plan->mode && null !== $plan->replaced) {
            $path = $this->repository->findOwnershipPath($plan->source->id, $plan->replaced->id)
                ?? $this->repository->findOwnershipPath($plan->replaced->id, $plan->source->id);
        }
        if (null === $path) {
            return;
        }
        $chain = implode(' -> ', $path);
        $this->logger->warning(sprintf('WebDAV: a MOVE was refused, it would have created a cycle of OWNS relations along %s.', $chain), [
            'sourceId' => $plan->source->id->toString(),
            'targetParentId' => $plan->targetParentId->toString(),
            'userId' => $userId->toString(),
        ]);
        $detail = "The destination is at or below the source, an element can't be moved into itself.";
        $ids = array_map(Uuid::fromString(...), $path);
        if (count($this->accessChecker->checkUserAccessToMultipleElements($userId, $ids)) === count($ids)) {
            $detail .= sprintf(' Chain of OWNS relations: %s.', $chain);
        }
        throw $this->client409ConflictExceptionFactory->createFromDetail($detail);
    }

    /**
     * The same access as for the same changes through the other endpoints of the API, so that a move can't hand out
     * access which the user couldn't hand out otherwise. Replacing a file hands all of its relations to the moved one,
     * which only the owner of both may do.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function assertAccess(WebDavMovePlan $plan, Uuid $userId): void
    {
        if (null !== $plan->newName) {
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $plan->source->id, AccessType::UPDATE);
        }
        if ($plan->changesParent() || WebDavMoveMode::MOVE !== $plan->mode) {
            foreach ($this->repository->getOwnsRelationIds($plan->sourceParentId, $plan->source->id) as $relationId) {
                if (!$this->accessChecker->hasAccessToElement($userId, $relationId, AccessType::DELETE)) {
                    throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Moving an element out of a folder requires delete access to the OWNS relation between them.');
                }
            }
        }
        // the same as for deleting it through the other endpoints of the API
        if ($plan->deletesSource) {
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $plan->source->id, AccessType::DELETE);
            $this->descendantDeletionService->assertContentCanBeDeleted($plan->source->id, 'The move deletes the source, which requires delete access to it without any condition.');
        }
        if (WebDavMoveMode::BINARY === $plan->mode && null !== $plan->replaced) {
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $plan->replaced->id, AccessType::UPDATE);

            return;
        }
        if (WebDavMoveMode::TAKEOVER === $plan->mode && null !== $plan->replaced) {
            if (!$this->repository->isOwnedByUser($userId, $plan->source->id) || !$this->repository->isOwnedByUser($userId, $plan->replaced->id)) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Replacing a file by a move requires ownership of both files.');
            }
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $plan->targetParentId, AccessType::CREATE);

            return;
        }
        if (WebDavMoveMode::MOVE === $plan->mode && $plan->changesParent()
            && [] === $this->repository->getOwnsRelationIds($plan->targetParentId, $plan->source->id)) {
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $plan->targetParentId, AccessType::CREATE);
            $this->accessGrantingRelationGuardService->assertMayCreate($userId, 'OWNS', $plan->source->id, $plan->targetParentId);
        }
    }

    private function assertNotLocked(WebDavMovePlan $plan, Uuid $userId, Request $request): void
    {
        $elements = [$plan->source->id, $plan->sourceParentId, $plan->targetParentId];
        if (null !== $plan->replaced) {
            $elements[] = $plan->replaced->id;
        }
        foreach ($elements as $elementId) {
            $this->elementLockGuardService->assertCanModify($userId, $elementId, $request);
        }
        // a new name or a replaced element also changes the members of the other folders which own them
        $changed = [];
        if (null !== $plan->newName) {
            $changed[] = $plan->source->id;
        }
        if (WebDavMoveMode::TAKEOVER === $plan->mode && null !== $plan->replaced) {
            $changed[] = $plan->replaced->id;
        }
        foreach ($changed as $elementId) {
            foreach ($this->repository->getOwnerIds($elementId) as $ownerId) {
                $this->elementLockGuardService->assertCanModifyFolderOf($userId, $ownerId, $elementId, $request);
            }
        }
    }
}
