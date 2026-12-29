<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\EtagService;
use App\Service\Rendition\RenditionPermissionService;
use App\Service\Rendition\RenditionService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteElementRenditionController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private RenditionPermissionService $renditionPermissionService,
        private RenditionService $renditionService,
        private EtagService $etagService,
        private LoggerInterface $logger,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * Removes the metadata of the rendition first, then its object. Same permissions as writing.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/{id}/rendition/{name}',
        name: 'delete-element-rendition',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
            'name' => '[a-z0-9][a-z0-9._-]*',
        ],
        methods: ['DELETE']
    )]
    #[EndpointRespectsElementLock]
    #[EndpointSupportsEtag(EtagType::RENDITION)]
    public function deleteElementRendition(string $id, string $name): NoContentResponse
    {
        $elementId = Uuid::fromString($id);
        $this->renditionPermissionService->assertMayWrite($elementId, $name);

        $deleted = $this->renditionService->deleteRenditions($elementId, static fn (string $renditionName): bool => $renditionName === $name);
        if ([] === $deleted) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        $this->logger->info('Rendition deleted.', [
            'elementId' => $elementId->toString(),
            'rendition' => $name,
            'userId' => $this->authProvider->getUserId()->toString(),
            'jobId' => $this->authProvider->getJobScope()?->jobId,
        ]);

        // there is no representation anymore
        $this->etagService->refreshCurrentRequestEtag();

        return new NoContentResponse();
    }
}
