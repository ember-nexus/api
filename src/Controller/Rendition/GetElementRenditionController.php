<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\Rendition\RenditionReadService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class GetElementRenditionController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private RenditionReadService $renditionReadService,
    ) {
    }

    /**
     * Behaves like `GET /<id>/file`; a rendition which does not exist yet is requested from the rendition workers.
     */
    #[EndpointCorsHeaders(
        requestHeaders: ['Range', 'If-Range'],
        exposedHeaders: ['Accept-Ranges', 'Content-Disposition', 'Content-Range', 'Repr-Digest', 'Retry-After'],
    )]
    #[Route(
        '/{id}/rendition/{name}',
        name: 'get-element-rendition',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
            'name' => '[a-z0-9][a-z0-9._-]*',
        ],
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::RENDITION)]
    public function getElementRendition(string $id, string $name, Request $request): Response
    {
        $elementId = Uuid::fromString($id);
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $elementId, AccessType::READ);

        return $this->renditionReadService->createResponse($elementId, $name, $request);
    }
}
