<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Service\Rendition\RenditionDefinitionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetRenditionDefinitionController extends AbstractController
{
    public function __construct(
        private RenditionDefinitionService $renditionDefinitionService,
    ) {
    }

    #[Route(
        '/rendition/{name}',
        name: 'get-rendition-definition',
        requirements: [
            'name' => '[a-z0-9][a-z0-9._-]*',
        ],
        methods: ['GET']
    )]
    public function getRenditionDefinition(string $name): JsonResponse
    {
        return new JsonResponse($this->renditionDefinitionService->toResponseArray($this->renditionDefinitionService->getOrFail($name)));
    }
}
