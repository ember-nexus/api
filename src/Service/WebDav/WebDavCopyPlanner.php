<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\Controller\WebDav\CopyWebDavController;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Security\AccessChecker;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\LockTokenService;
use App\Type\AccessType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavCopyItem;
use App\Type\WebDav\WebDavCopyJob;
use App\Type\WebDav\WebDavCopyPlan;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavNode;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides what a `COPY` request does and whether it may do it. Nothing is changed.
 *
 * What is copied is the content as WebDAV shows it: the readable files and folders below the source. An element which is
 * reachable more than once is copied once.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class WebDavCopyPlanner
{
    private const int MAX_CHILDREN = 10000;

    public function __construct(
        private WebDavDestinationResolver $destinationResolver,
        private WebDavTreeRepositoryInterface $treeRepository,
        private WebDavMoveRepository $repository,
        private WebDavCycleGuardService $cycleGuardService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private AccessChecker $accessChecker,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockGuardService $elementLockGuardService,
        private LockTokenService $lockTokenService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private WebDavOverwriteService $webDavOverwriteService,
        private WebDavNameService $webDavNameService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
    ) {
    }

    /**
     * @param WebDavResolvedPath $sourcePath the resolved path of the request
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function plan(WebDavResolvedPath $sourcePath, WebDavDestination $destination, Uuid $userId, Request $request): WebDavCopyPlan
    {
        $source = $sourcePath->getLastElement();
        if (null === $source) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate("The root of a WebDAV path can't be copied.");
        }
        $recursive = $source->kind->isCollection();
        if ($recursive && null !== $destination->depth) {
            if ('0' !== $destination->depth && 'infinity' !== $destination->depth) {
                throw $this->client400BadContentExceptionFactory->createFromDetail("The header 'Depth' must be 0 or infinity.");
            }
            $recursive = 'infinity' === $destination->depth;
        }

        $path = $this->destinationResolver->resolve($destination, $userId);
        $replaced = $path->isNew() ? null : $path->getLastElement();
        $parentId = $path->isNew() ? $path->getLastId() : $path->getParentIdOfLastElement();
        $segment = $path->isNew() ? (string) $path->newName : (string) $replaced?->segment;

        $removed = null;
        if (null !== $replaced) {
            $this->assertMayBeOverwritten($source, $replaced, $destination);
            if ($source->kind->isCollection() || $replaced->kind->isCollection()) {
                // the destination is removed first, then it is a copy to a new path
                $removed = $replaced;
                $replaced = null;
                // a generated suffix of the removed element does not become part of the name of the copy
                $segment = $this->webDavNameService->removeGeneratedSuffix($removed->requestedSegment, $removed->id);
            } else {
                $this->assertMayBeReplaced($source, $replaced);
            }
        }
        if (null === $replaced && $source->kind->isCollection()) {
            $chain = $this->repository->findOwnershipPath($source->id, $parentId);
            if (null !== $chain && [] !== $chain) {
                $this->cycleGuardService->refuse($chain, CopyWebDavController::METHOD, 'copied', $userId);
            }
        }
        $this->assertAccessAndLocks($replaced, $parentId, $userId, $request);
        if (null !== $removed) {
            $this->webDavOverwriteService->assertCanBeRemoved($removed, $parentId, $source->id, $userId, $request);
        }

        $items = $this->collectItems($source, $recursive, $userId);

        $maxElements = $this->emberNexusConfiguration->getWebDavCopyMaxSynchronousElements();
        $maxBytes = $this->emberNexusConfiguration->getWebDavCopyMaxSynchronousBytes();
        // files are only looked at if the number of elements allows to copy them within the request
        $synchronous = count($items) <= $maxElements && $this->getFileSize($items) <= $maxBytes;
        // a large copy is visible right away, what is too large for the request follows
        $rootFilePending = !$synchronous && null === $replaced && $this->getFileSize([$items[0]]) > $maxBytes;
        $tokenHashes = array_map(WebDavCopyJob::hashLockToken(...), $this->lockTokenService->getSubmittedTokens($request));
        $job = new WebDavCopyJob($userId, $parentId, $segment, $replaced?->id, $items, $rootFilePending, $tokenHashes);

        return new WebDavCopyPlan($job, $path, $synchronous, $removed);
    }

    private function assertMayBeOverwritten(WebDavPathElement $source, WebDavPathElement $replaced, WebDavDestination $destination): void
    {
        if ($replaced->id->toString() === $source->id->toString()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Source and destination are the same.');
        }
        if (!$destination->overwrite) {
            throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate("The destination exists already and the header 'Overwrite' is 'F'.");
        }
    }

    private function assertMayBeReplaced(WebDavPathElement $source, WebDavPathElement $replaced): void
    {
        if (WebDavNodeKind::IMPLICIT_FILE === $replaced->kind && $this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Implicit files and folders are read only in WebDAV.');
        }
        if (!$this->elementService->hasFile($this->elementManager->getElementOrFail($source->id))) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("The element has no file, it can't replace the file of the destination.");
        }
    }

    /**
     * Reading the source has been checked while its path was resolved.
     */
    private function assertAccessAndLocks(?WebDavPathElement $replaced, Uuid $parentId, Uuid $userId, Request $request): void
    {
        if (null === $replaced) {
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::CREATE);
            $this->elementLockGuardService->assertCanModify($userId, $parentId, $request);

            return;
        }
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $replaced->id, AccessType::UPDATE);
        $this->elementLockGuardService->assertCanModify($userId, $replaced->id, $request);
    }

    /**
     * Breadth first walk, so that parents come before their children.
     *
     * @return non-empty-list<WebDavCopyItem>
     */
    private function collectItems(WebDavPathElement $source, bool $recursive, Uuid $userId): array
    {
        $maxElements = $this->emberNexusConfiguration->getWebDavCopyMaxElements();
        /** @var non-empty-list<array{Uuid, bool, bool}> $elements id, whether it is implicit, whether it is a folder */
        $elements = [[$source->id, $this->isImplicit($source->kind), $source->kind->isCollection()]];
        $indices = [$source->id->toString() => 0];
        /** @var array<int, list<array{int, int}>> $links */
        $links = [];
        for ($index = 0; $recursive && isset($elements[$index]); ++$index) {
            if (!$elements[$index][2]) {
                continue;
            }
            foreach ($this->getReadableChildren($elements[$index][0], $userId) as $child) {
                $id = $child->id->toString();
                if (!isset($indices[$id])) {
                    $indices[$id] = count($elements);
                    $elements[] = [$child->id, $this->isImplicit($child->getKind()), $child->getKind()->isCollection()];
                    $this->assertWithinLimit(count($elements), $maxElements);
                }
                $links[max($index, $indices[$id])][] = [$index, $indices[$id]];
            }
        }

        $items = [];
        foreach ($elements as $index => [$id, $implicit, $collection]) {
            $items[] = new WebDavCopyItem($id, Uuid::generate(), $implicit, $collection, $links[$index] ?? []);
        }

        return $items;
    }

    private function assertWithinLimit(int $count, int $limit): void
    {
        if ($count > $limit) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf('More than %d files and folders would be copied, copy them in smaller parts.', $limit));
        }
    }

    /**
     * @return list<WebDavNode>
     */
    private function getReadableChildren(Uuid $parentId, Uuid $userId): array
    {
        $rows = $this->treeRepository->getChildren($parentId, self::MAX_CHILDREN + 1);
        // nothing is left out silently
        $this->assertWithinLimit(count($rows), self::MAX_CHILDREN);
        $children = array_values(array_filter($rows, static fn (WebDavNode $child): bool => $child->getKind()->isVisible()));
        $readable = [];
        foreach ($this->accessChecker->checkUserAccessToMultipleElements($userId, array_map(static fn (WebDavNode $child): Uuid => $child->id, $children)) as $id) {
            $readable[$id->toString()] = true;
        }

        return array_values(array_filter($children, static fn (WebDavNode $child): bool => isset($readable[$child->id->toString()])));
    }

    private function isImplicit(WebDavNodeKind $kind): bool
    {
        return WebDavNodeKind::IMPLICIT_FILE === $kind || WebDavNodeKind::IMPLICIT_FOLDER === $kind;
    }

    /**
     * @param list<WebDavCopyItem> $items
     */
    private function getFileSize(array $items): int
    {
        $size = 0;
        foreach ($items as $item) {
            $element = $this->elementManager->getElementOrFail($item->sourceId);
            /** @var array{contentLength?: int}|null $file */
            $file = $element->hasProperty('file') ? $element->getProperty('file') : null;
            $size += $file['contentLength'] ?? 0;
        }

        return $size;
    }
}
