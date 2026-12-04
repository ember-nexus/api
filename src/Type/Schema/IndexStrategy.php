<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * One way of a database to provide an index for an intent, and the first version of the database which can do it.
 */
final readonly class IndexStrategy
{
    /**
     * @param string $indexType      what the database calls the index, e.g. `RANGE`
     * @param string $minimumVersion the first version of the database which supports the index
     */
    public function __construct(
        public string $indexType,
        public string $minimumVersion,
    ) {
    }

    /**
     * @param string|null $serverVersion the version of the database, null if it is not known, which assumes that the
     *                                   database is capable
     */
    public function isSupportedBy(?string $serverVersion): bool
    {
        return null === $serverVersion || version_compare($serverVersion, $this->minimumVersion, '>=');
    }
}
