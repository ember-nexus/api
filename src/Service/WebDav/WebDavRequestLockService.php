<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Service\ElementRequestLockService;
use App\Service\FileCreationLockService;
use App\Type\Uuid;
use Closure;

/**
 * The locks which `MOVE` and `COPY` hold while they write. Each method returns how to release what it took, or null if
 * another request is busy with it.
 */
class WebDavRequestLockService
{
    public function __construct(
        private ElementRequestLockService $elementRequestLockService,
        private FileCreationLockService $fileCreationLockService,
        private WebDavCreationLockService $webDavCreationLockService,
    ) {
    }

    /**
     * Keeps other requests away from an element and its file.
     */
    public function lockElement(Uuid $elementId): ?Closure
    {
        $token = $this->elementRequestLockService->acquire($elementId);
        if (null === $token) {
            return null;
        }
        // no upload may write a file of the element while it is moved or replaced
        $fileToken = $this->fileCreationLockService->acquire($elementId);
        if (null === $fileToken || $this->fileCreationLockService->hasRunningReplacement($elementId)) {
            if (null !== $fileToken) {
                $this->fileCreationLockService->release($elementId, $fileToken);
            }
            $this->elementRequestLockService->release($elementId, $token);

            return null;
        }

        return function () use ($elementId, $token, $fileToken): void {
            $this->fileCreationLockService->release($elementId, $fileToken);
            $this->elementRequestLockService->release($elementId, $token);
        };
    }

    /**
     * Reserves a name which does not exist yet.
     */
    public function lockName(Uuid $parentId, string $name): ?Closure
    {
        $token = $this->webDavCreationLockService->acquire($parentId, $name);
        if (null === $token) {
            return null;
        }

        return function () use ($parentId, $name, $token): void {
            $this->webDavCreationLockService->release($parentId, $name, $token);
        };
    }
}
