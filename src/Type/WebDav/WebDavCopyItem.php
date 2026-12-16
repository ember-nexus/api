<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;

/**
 * One file or folder which a `COPY` creates.
 */
final readonly class WebDavCopyItem
{
    /**
     * @param Uuid                  $copyId   decided in advance, so that an interrupted copy can be resumed
     * @param bool                  $implicit whether the source is an implicit file or folder, whose copy is a plain
     *                                        `File` or `Folder`
     * @param list<array{int, int}> $links    `OWNS` relations among the copies, as indices of parent and child, which are
     *                                        created together with this item
     */
    public function __construct(
        public Uuid $sourceId,
        public Uuid $copyId,
        public bool $implicit,
        public bool $collection,
        public array $links = [],
    ) {
    }
}
