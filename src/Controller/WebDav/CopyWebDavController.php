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
use App\Service\QueueService;
use App\Service\WebDav\WebDavCopyPlanner;
use App\Service\WebDav\WebDavCopyService;
use App\Service\WebDav\WebDavDestinationParser;
use App\Service\WebDav\WebDavDestinationResolver;
use App\Service\WebDav\WebDavOverwriteService;
use App\Service\WebDav\WebDavPathService;
use App\Service\WebDav\WebDavRequestLockService;
use App\Type\EtagType;
use App\Type\RabbitMQQueueType;
use App\Type\Response\AcceptedResponse;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use App\Type\WebDav\WebDavCopyPlan;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class CopyWebDavController extends AbstractController
{
    public const string METHOD = 'COPY';

    public function __construct(
        private AuthProvider $authProvider,
        private WebDavDestinationParser $webDavDestinationParser,
        private WebDavCopyPlanner $webDavCopyPlanner,
        private WebDavCopyService $webDavCopyService,
        private WebDavDestinationResolver $webDavDestinationResolver,
        private WebDavRequestLockService $webDavRequestLockService,
        private QueueService $queueService,
        private WebDavOverwriteService $webDavOverwriteService,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Depth', 'Destination', 'If', 'Overwrite'], exposedHeaders: ['Location'])]
    #[Route(
        '/webdav/{path}',
        name: 'copy-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function copyWebDav(Request $request): Response
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $destination = $this->webDavDestinationParser->parse($request);
        $plan = $this->webDavCopyPlanner->plan($path, $destination, $this->authProvider->getUserId(), $request);
        $this->copyExclusively($plan, $destination);

        $location = '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$plan->destination->getCanonicalPath();
        $location .= $path->isCollection() ? '/' : '';
        if (!$plan->synchronous) {
            return new AcceptedResponse($location);
        }

        return null === $plan->job->replacedId && null === $plan->removed ? new CreatedResponse($location) : new NoContentResponse();
    }

    private function copyExclusively(WebDavCopyPlan $plan, WebDavDestination $destination): void
    {
        $job = $plan->job;
        $busy = fn (): Client409ConflictException => $this->client409ConflictExceptionFactory->createFromDetail('Another request is currently modifying the destination, please retry once it has finished.');
        $releases = [];
        try {
            $releases[] = (null === $job->replacedId
                ? $this->webDavRequestLockService->lockName($job->parentId, $job->segment)
                : $this->webDavRequestLockService->lockElement($job->replacedId)) ?? throw $busy();
            if (null !== $plan->removed) {
                $releases[] = $this->webDavRequestLockService->lockElement($plan->removed->id) ?? throw $busy();
            }
            // another request may have created or replaced the destination before it was locked
            $current = $this->webDavDestinationResolver->resolve($destination, $job->userId);
            $replacedId = $current->isNew() ? null : $current->getLastElement()?->id;
            if ($replacedId?->toString() !== ($job->replacedId ?? $plan->removed?->id)?->toString()) {
                throw $busy();
            }
            if (null !== $plan->removed) {
                $this->webDavOverwriteService->remove($plan->removed, $job->parentId);
            }
            if ($plan->synchronous) {
                $this->webDavCopyService->copy($job);

                return;
            }
            if (null === $job->replacedId) {
                $this->webDavCopyService->createRoot($job);
            }
            $this->queueService->publishEvent(RabbitMQQueueType::WEBDAV_COPY_QUEUE, $job->toMessage());
        } finally {
            foreach (array_reverse($releases) as $release) {
                $release();
            }
        }
    }
}
