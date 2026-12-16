<?php

declare(strict_types=1);

namespace App\Service;

use Throwable;

/**
 * Marks writes which re-create existing relations, e.g. when `MOVE` of WebDAV lets a file take over the relations of
 * the file it replaces: the new relations get new ids, but keep the `updatedAt` of the ones they replace. `createdAt`,
 * `createdBy` and `updatedBy` are kept by their listeners anyway if they are set.
 */
class OriginalTimestampWriteService
{
    private int $depth = 0;

    public function isActive(): bool
    {
        return $this->depth > 0;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Throwable whatever the callback throws
     */
    public function run(callable $callback): mixed
    {
        ++$this->depth;
        try {
            return $callback();
        } finally {
            --$this->depth;
        }
    }
}
