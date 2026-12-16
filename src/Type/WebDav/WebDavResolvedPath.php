<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;

/**
 * The result of resolving a request path: the root, the elements below it, and for write requests optionally the
 * literal name of a not yet existing last segment.
 */
final readonly class WebDavResolvedPath
{
    /**
     * @param list<WebDavPathElement> $elements resolved elements below the root, in path order
     */
    public function __construct(
        public Uuid $rootId,
        public array $elements,
        public ?string $newName = null,
        public bool $hadTrailingSlash = false,
    ) {
    }

    public function isNew(): bool
    {
        return null !== $this->newName;
    }

    /**
     * The deepest resolved element; for a new target this is the parent of the target.
     */
    public function getLastElement(): ?WebDavPathElement
    {
        return $this->elements[count($this->elements) - 1] ?? null;
    }

    public function getLastId(): Uuid
    {
        $last = $this->getLastElement();

        return null === $last ? $this->rootId : $last->id;
    }

    /**
     * The parent of the deepest resolved element: the element before it, or the root.
     */
    public function getParentIdOfLastElement(): Uuid
    {
        $count = count($this->elements);

        return $count >= 2 ? $this->elements[$count - 2]->id : $this->rootId;
    }

    /**
     * The root is always a collection.
     */
    public function isCollection(): bool
    {
        $last = $this->getLastElement();

        return null === $last || $last->kind->isCollection();
    }

    /**
     * @return list<Uuid> root and all resolved elements
     */
    public function getIds(): array
    {
        $ids = [$this->rootId];
        foreach ($this->elements as $element) {
            $ids[] = $element->id;
        }

        return $ids;
    }

    /**
     * Internal path (`<root uuid>/<segment>/…`, without the URL prefix of the route) of the deepest resolved element, collections end with a slash. Percent-encoded.
     */
    public function getPath(): string
    {
        $path = $this->rootId->toString().'/';
        foreach ($this->elements as $element) {
            $path .= rawurlencode($element->segment).($element->kind->isCollection() ? '/' : '');
        }

        return $path;
    }

    /**
     * Whether the request used the canonical path: every segment is the generated one and collections (but not files)
     * ended with a slash. Several request paths can lead to the same element; only the canonical one is the
     * authoritative one, all others should be redirected.
     *
     * For a new target only the existing part of the path is considered, its kind is not known yet.
     */
    public function isCanonical(): bool
    {
        foreach ($this->elements as $element) {
            if ($element->segment !== $element->requestedSegment) {
                return false;
            }
        }

        return $this->isNew() || $this->hadTrailingSlash === $this->isCollection();
    }

    /**
     * The canonical, percent-encoded internal path of the request target; for a new target the new name is appended literally.
     */
    public function getCanonicalPath(): string
    {
        return null === $this->newName ? $this->getPath() : $this->getPath().rawurlencode($this->newName);
    }
}
