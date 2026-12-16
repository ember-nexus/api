<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * Marks an endpoint which changes the element in its route parameter `id`, or its file: if the element is locked, the
 * request is answered with 423. See ElementLockControllerEventListener.
 *
 * Elements of the types `File` and `Folder` are locked as a whole. Every other element is only locked for changes of its
 * file: endpoints with `$onlyForExplicitElements` ignore locks on them.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
readonly class EndpointRespectsElementLock
{
    public function __construct(
        private bool $onlyForExplicitElements = false,
    ) {
    }

    public function isOnlyForExplicitElements(): bool
    {
        return $this->onlyForExplicitElements;
    }
}
