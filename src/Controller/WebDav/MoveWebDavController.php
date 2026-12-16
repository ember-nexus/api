<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\DescendantDeletionService;
use App\Service\ElementRequestLockService;
use App\Service\FileCreationLockService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavDestinationParser;
use App\Service\WebDav\WebDavMoveLockService;
use App\Service\WebDav\WebDavMovePlanner;
use App\Service\WebDav\WebDavMoveService;
use App\Service\WebDav\WebDavPathService;
use App\Type\EtagType;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavMoveMode;
use App\Type\WebDav\WebDavMovePlan;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class MoveWebDavController extends AbstractController
{
    public const string METHOD = 'MOVE';

    public function __construct(
        private AuthProvider $authProvider,
        private WebDavDestinationParser $webDavDestinationParser,
        private WebDavMovePlanner $webDavMovePlanner,
        private WebDavMoveService $webDavMoveService,
        private WebDavMoveLockService $webDavMoveLockService,
        private WebDavCreationLockService $webDavCreationLockService,
        private ElementRequestLockService $elementRequestLockService,
        private FileCreationLockService $fileCreationLockService,
        private DescendantDeletionService $descendantDeletionService,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Depth', 'Destination', 'If', 'Overwrite'], exposedHeaders: ['Location'])]
    #[Route(
        '/webdav/{path}',
        name: 'move-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function moveWebDav(Request $request): Response
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $destination = $this->webDavDestinationParser->parse($request);
        $userId = $this->authProvider->getUserId();
        $plan = $this->webDavMovePlanner->plan($path, $destination, $userId, $request);
        $plan = $this->moveExclusively($plan, $path, $destination, $userId, $request);

        if (WebDavMoveMode::MOVE !== $plan->mode) {
            return new NoContentResponse();
        }
        $location = '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$plan->destination->getCanonicalPath();

        return new CreatedResponse($location.($plan->source->kind->isCollection() ? '/' : ''));
    }

    private function moveExclusively(WebDavMovePlan $plan, WebDavResolvedPath $path, WebDavDestination $destination, Uuid $userId, Request $request): WebDavMovePlan
    {
        $releases = [];
        $busy = fn (): Client409ConflictException => $this->client409ConflictExceptionFactory->createFromDetail('Another request is currently modifying the source or the destination, please retry once it has finished.');
        try {
            $elementIds = [$plan->source->id];
            if (null !== $plan->replaced) {
                $elementIds[] = $plan->replaced->id;
            }
            // a folder which is still empty can get its first child from a concurrent move, so it counts as well
            $ownsOthers = $plan->source->kind->isCollection();
            foreach ($elementIds as $elementId) {
                $token = $this->elementRequestLockService->acquire($elementId);
                if (null === $token) {
                    throw $busy();
                }
                $releases[] = function () use ($elementId, $token): void {
                    $this->elementRequestLockService->release($elementId, $token);
                };
                // no upload may write a file of the element while it is moved or replaced
                $fileToken = $this->fileCreationLockService->acquire($elementId);
                if (null === $fileToken) {
                    throw $busy();
                }
                $releases[] = function () use ($elementId, $fileToken): void {
                    $this->fileCreationLockService->release($elementId, $fileToken);
                };
                if ($this->fileCreationLockService->hasRunningReplacement($elementId)) {
                    throw $busy();
                }
                $ownsOthers = $ownsOthers || [] !== $this->descendantDeletionService->getChildIds($elementId);
            }
            if ($ownsOthers) {
                $token = $this->webDavMoveLockService->acquire();
                if (null === $token) {
                    throw $busy();
                }
                $releases[] = function () use ($token): void {
                    $this->webDavMoveLockService->release($token);
                };
            }
            if ($plan->destination->isNew()) {
                $parentId = $plan->targetParentId;
                $name = (string) $plan->destination->newName;
                $token = $this->webDavCreationLockService->acquire($parentId, $name);
                if (null === $token) {
                    throw $busy();
                }
                $releases[] = function () use ($parentId, $name, $token): void {
                    $this->webDavCreationLockService->release($parentId, $name, $token);
                };
            }

            // checked again, now that nothing of it can change anymore
            $current = $this->webDavMovePlanner->plan($path, $destination, $userId, $request);
            if ($current->mode !== $plan->mode || $current->replaced?->id->toString() !== $plan->replaced?->id->toString()) {
                throw $busy();
            }
            $this->webDavMoveService->move($current);

            return $current;
        } finally {
            foreach (array_reverse($releases) as $release) {
                $release();
            }
        }
    }
}
