<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * Life cycle of a migration: it is created as `pending`, put into the queue with a run request (`queued`), executed
 * in the background by `migration:run` (`running`) and ends as `succeeded` or `failed`. Migrations which did not run
 * yet or failed can be `cancelled`, failed migrations can be queued again.
 */
enum MigrationStatus: string
{
    case PENDING = 'pending';
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function canBeQueued(): bool
    {
        return in_array($this, [self::PENDING, self::FAILED], true);
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::PENDING, self::QUEUED, self::FAILED], true);
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::CANCELLED], true);
    }
}
