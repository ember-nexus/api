<?php

declare(strict_types=1);

namespace App\Service;

use Throwable;

/**
 * Marks writes of data which the API derives from an element itself, e.g. the vectors of embeddings which a
 * background job calculates. Such writes change `updatedAt`, but keep `updatedBy`: nobody changed the element.
 */
class DerivedDataWriteService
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
