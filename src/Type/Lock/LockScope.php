<?php

declare(strict_types=1);

namespace App\Type\Lock;

/**
 * RFC 4918, section 14.13: an exclusive lock is the only lock on an element, shared locks can be held by several users
 * at once.
 */
enum LockScope: string
{
    case EXCLUSIVE = 'exclusive';
    case SHARED = 'shared';
}
