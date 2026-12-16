<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Lock\LockScope;

/**
 * The `DAV:lockinfo` of a LOCK request.
 */
final readonly class WebDavLockRequest
{
    public function __construct(
        public LockScope $scope,
        public ?string $owner,
    ) {
    }
}
