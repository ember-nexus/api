<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Helper\Regex;
use App\Service\Rendition\RenditionDefinitionService;
use App\Service\Rendition\RenditionPermissionService;
use App\Service\Rendition\RenditionUploadService;
use App\Type\EtagType;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PutElementRenditionController extends AbstractController
{
    public function __construct(
        private RenditionDefinitionService $renditionDefinitionService,
        private RenditionPermissionService $renditionPermissionService,
        private RenditionUploadService $renditionUploadService,
    ) {
    }

    /**
     * Writes a rendition with the contract of the direct upload of files; answers 201 if it is new and 204 if it
     * replaced one. Needs update access and the capability `rendition.write` or `rendition.write.<name>`.
     */
    #[EndpointCorsHeaders(
        requestHeaders: ['Content-Disposition', 'Content-Digest', 'Repr-Digest'],
        exposedHeaders: ['ETag'],
    )]
    #[EndpointSupportsIdempotencyKey(fingerprintBody: false)]
    #[Route(
        '/{id}/rendition/{name}',
        name: 'put-element-rendition',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
            'name' => '[a-z0-9][a-z0-9._-]*',
        ],
        methods: ['PUT']
    )]
    #[EndpointRespectsElementLock]
    #[EndpointSupportsEtag(EtagType::RENDITION)]
    public function putElementRendition(string $id, string $name, Request $request): Response
    {
        $elementId = Uuid::fromString($id);
        $this->renditionPermissionService->assertMayWrite($elementId, $name);
        $this->renditionDefinitionService->getOrFail($name);

        return $this->renditionUploadService->write($elementId, $name, $request);
    }
}
