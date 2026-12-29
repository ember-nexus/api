<?php

declare(strict_types=1);

namespace App\Controller\File;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Helper\Regex;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementFileResponseService;
use App\Service\ElementManager;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\BinaryStreamResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class GetElementFileController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ElementManager $elementManager,
        private ElementFileResponseService $elementFileResponseService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(
        requestHeaders: ['Range', 'If-Range'],
        exposedHeaders: ['Accept-Ranges', 'Content-Disposition', 'Content-Range', 'Repr-Digest'],
    )]
    #[Route(
        '/{id}/file',
        name: 'get-element-file',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function getElementFile(string $id, Request $request): BinaryStreamResponse
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        if (!$this->accessChecker->hasAccessToElement($userId, $elementId, AccessType::READ)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $this->elementFileResponseService->createResponse($this->elementManager->getElementOrFail($elementId), $request);
    }
}
