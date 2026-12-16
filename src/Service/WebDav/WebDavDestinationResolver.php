<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Type\Uuid;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavResolvedPath;

/**
 * Resolves the destination of `MOVE` and `COPY`, which may or may not exist yet.
 */
class WebDavDestinationResolver
{
    public function __construct(
        private WebDavPathService $webDavPathService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    public function resolve(WebDavDestination $destination, Uuid $userId): WebDavResolvedPath
    {
        try {
            $path = $this->webDavPathService->resolvePath($destination->path, $userId, true);
        } catch (Client404NotFoundException) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The parent collection of the destination does not exist.');
        }
        if (!$path->isNew() && null === $path->getLastElement()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate("The root of a WebDAV path can't be replaced.");
        }

        return $path;
    }
}
