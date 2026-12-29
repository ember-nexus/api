<?php

declare(strict_types=1);

namespace App\Controller\File;

use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\ElementFileRemovalService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteElementFileController extends AbstractController
{
    public function __construct(
        private ElementAccessGuardService $elementAccessGuardService,
        private AuthProvider $authProvider,
        private ElementFileRemovalService $elementFileRemovalService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    #[EndpointRespectsElementLock]
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/{id}/file',
        name: 'delete-element-file',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['DELETE']
    )]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function deleteElementFile(string $id): NoContentResponse
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::UPDATE);

        $element = $this->elementManager->getElementOrFail($elementId);
        if (!$this->elementService->hasFile($element)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $this->elementFileRemovalService->removeFile($element);

        return new NoContentResponse();
    }
}
