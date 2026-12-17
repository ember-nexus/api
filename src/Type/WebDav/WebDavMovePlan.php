<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;

/**
 * What a `MOVE` request is going to do.
 */
final readonly class WebDavMovePlan
{
    /**
     * @param WebDavPathElement|null $replaced      the element at the destination which is replaced
     * @param string|null            $newName       the new `name` of the moved element, null if it keeps its name
     * @param bool                   $deletesSource whether the source element is deleted, only its content is moved
     * @param WebDavPathElement|null $removed       the element at the destination which is removed before the move
     */
    public function __construct(
        public WebDavMoveMode $mode,
        public WebDavPathElement $source,
        public Uuid $sourceParentId,
        public Uuid $targetParentId,
        public ?WebDavPathElement $replaced,
        public ?string $newName,
        public WebDavResolvedPath $destination,
        public bool $deletesSource = false,
        public ?WebDavPathElement $removed = null,
    ) {
    }

    public function changesParent(): bool
    {
        return $this->sourceParentId->toString() !== $this->targetParentId->toString();
    }
}
