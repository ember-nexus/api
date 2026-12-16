<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\Etag\Event\FileEtagEvent;
use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Service\CapabilityService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\Lock\ElementLockService;
use App\Type\Lock\ElementLock;
use App\Type\Uuid;
use App\Type\WebDav\WebDavListingEntry;
use App\Type\WebDav\WebDavResolvedPath;
use App\Type\WebDav\WebDavResource;
use ArrayAccess;
use DateTimeInterface;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Collects the live properties which PROPFIND shows: of the target of the request and, for `Depth: 1`, of its readable
 * children. Access has been checked by the path resolution (target) and the listing (children).
 */
class WebDavPropfindService
{
    public function __construct(
        private WebDavPathService $webDavPathService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private ElementLockService $elementLockService,
        private CapabilityService $capabilityService,
    ) {
    }

    /**
     * @return list<WebDavResource> the target first, then its children
     *
     * @throws Client400BadContentException
     * @throws Client403ForbiddenException
     * @throws Client404NotFoundException
     */
    public function collect(WebDavResolvedPath $path, Uuid $userId, bool $includeChildren): array
    {
        $children = $includeChildren && $path->isCollection() ? $this->webDavPathService->listChildren($path, $userId) : [];

        $ids = [$path->getLastId(), ...array_map(static fn (WebDavListingEntry $entry): Uuid => $entry->node->id, $children)];
        $elements = [];
        foreach ($this->elementManager->getElements($ids) as $element) {
            $elements[$this->elementService->getElementId($element)->toString()] = $element;
        }

        $locks = $this->elementLockService->getLocksMany($ids);
        // locks of depth infinity above the target protect the target and everything it lists
        $inherited = $this->elementLockService->getInheritedLocks($path->getLastId());
        $targetLocks = [...($locks[$path->getLastId()->toString()] ?? []), ...$inherited];
        $inheritedByChildren = array_values(array_filter($targetLocks, static fn (ElementLock $lock): bool => $lock->infinite));
        if ([] !== $targetLocks) {
            $locks[$path->getLastId()->toString()] = $targetLocks;
        }
        // and a child can be covered through another folder which owns it
        $throughOtherOwners = [] === $children ? [] : $this->elementLockService->getLocksOfOtherOwners($path->getLastId());
        foreach ($children as $child) {
            $id = $child->node->id->toString();
            $childLocks = [];
            foreach ([...($locks[$id] ?? []), ...$inheritedByChildren, ...($throughOtherOwners[$id] ?? [])] as $lock) {
                $childLocks[$lock->token] = $lock;
            }
            if ([] !== $childLocks) {
                $locks[$id] = array_values($childLocks);
            }
        }
        $canSeeAllTokens = [] !== $locks && $this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_LOCK_UNLOCK);

        $target = $path->getLastElement();
        $targetElement = $elements[$path->getLastId()->toString()] ?? null;
        $resources = [
            $this->createResource(
                '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$path->getPath(),
                $path->isCollection(),
                null === $target ? $this->getRootDisplayName($path, $targetElement) : $target->segment,
                $path->getLastId(),
                $targetElement,
                $locks[$path->getLastId()->toString()] ?? [],
                $userId,
                $canSeeAllTokens
            ),
        ];
        foreach ($children as $child) {
            $resources[] = $this->createResource(
                '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$child->path,
                $child->kind->isCollection(),
                $child->segment,
                $child->node->id,
                $elements[$child->node->id->toString()] ?? null,
                $locks[$child->node->id->toString()] ?? [],
                $userId,
                $canSeeAllTokens
            );
        }

        return $resources;
    }

    private function getRootDisplayName(WebDavResolvedPath $path, NodeElementInterface|RelationElementInterface|null $element): string
    {
        /** @psalm-suppress MixedAssignment */
        $name = null !== $element && $element->hasProperty('name') ? $element->getProperty('name') : null;
        if (is_string($name) && '' !== trim($name)) {
            return $name;
        }

        return $path->rootId->toString();
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    /**
     * @param list<ElementLock> $locks
     */
    private function createResource(string $href, bool $isCollection, string $displayName, Uuid $id, NodeElementInterface|RelationElementInterface|null $element, array $locks, Uuid $userId, bool $canSeeAllTokens): WebDavResource
    {
        // the locked path is only told if the request used it, it could name folders which the user can't read
        $locks = array_map(
            static fn (ElementLock $lock): ElementLock => null === $lock->root || str_starts_with($href, rtrim($lock->root, '/')) ? $lock : $lock->withoutRoot(),
            $locks
        );
        $visibleTokens = [];
        foreach ($locks as $lock) {
            if ($canSeeAllTokens || $lock->userId->toString() === $userId->toString()) {
                $visibleTokens[] = $lock->token;
            }
        }
        if (null === $element) {
            return new WebDavResource($href, $isCollection, $displayName, locks: $locks, visibleLockTokens: $visibleTokens);
        }
        $createdAt = $this->getDate($element, 'createdAt');
        $lastModified = $this->getDate($element, 'updatedAt');
        if ($isCollection || !$this->elementService->hasFile($element)) {
            return new WebDavResource($href, $isCollection, $displayName, $createdAt, $lastModified, locks: $locks, visibleLockTokens: $visibleTokens);
        }

        [$contentLength, $contentType] = $this->getFileFacts($element);

        return new WebDavResource($href, false, $displayName, $createdAt, $lastModified, $contentLength, $contentType, $this->getQuotedFileEtag($id), $locks, $visibleTokens);
    }

    private function getDate(NodeElementInterface|RelationElementInterface $element, string $property): ?DateTimeInterface
    {
        /** @psalm-suppress MixedAssignment */
        $value = $element->hasProperty($property) ? $element->getProperty($property) : null;

        return $value instanceof DateTimeInterface ? $value : null;
    }

    /**
     * @return array{0: int|null, 1: string|null} size in bytes and mime type of the stored file
     */
    private function getFileFacts(NodeElementInterface|RelationElementInterface $element): array
    {
        /** @psalm-suppress MixedAssignment */
        $file = $element->hasProperty('file') ? $element->getProperty('file') : null;
        if (!is_array($file) && !($file instanceof ArrayAccess)) {
            return [null, null];
        }
        /** @psalm-suppress MixedAssignment */
        $contentLength = $file['contentLength'] ?? null;
        /** @psalm-suppress MixedAssignment */
        $contentType = $file['mimeType'] ?? null;

        return [
            is_int($contentLength) ? $contentLength : null,
            is_string($contentType) && '' !== $contentType ? $contentType : null,
        ];
    }

    /**
     * The same entity tag as the `ETag` header of `GET`.
     */
    private function getQuotedFileEtag(Uuid $id): ?string
    {
        $event = new FileEtagEvent($id);
        $this->eventDispatcher->dispatch($event);
        $etag = $event->getEtag();

        return null === $etag ? null : sprintf('"%s"', $etag->getEtag());
    }
}
