<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;

/**
 * The facts about an element which are needed to place it in the WebDAV tree.
 */
final readonly class WebDavNode
{
    public function __construct(
        public Uuid $id,
        public mixed $name,
        public bool $hasFolderType,
        public bool $hasFileType,
        public bool $ownsFileLikeChild,
        public bool $hasBinary,
    ) {
    }

    /**
     * First matching rule wins: explicit types beat implicit rules, and the implicit folder check only looks one level
     * down.
     */
    public function getKind(): WebDavNodeKind
    {
        return match (true) {
            $this->hasFolderType => WebDavNodeKind::FOLDER,
            $this->hasFileType => WebDavNodeKind::FILE,
            $this->ownsFileLikeChild => WebDavNodeKind::IMPLICIT_FOLDER,
            $this->hasBinary => WebDavNodeKind::IMPLICIT_FILE,
            default => WebDavNodeKind::INVISIBLE,
        };
    }
}
