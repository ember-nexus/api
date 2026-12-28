<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Service\CollectionService;
use App\Service\Rendition\RenditionDefinitionService;
use App\Type\Response\CollectionResponse;
use EmberNexusBundle\Service\RenditionDefinitionConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetRenditionDefinitionCollectionController extends AbstractController
{
    public function __construct(
        private RenditionDefinitionService $renditionDefinitionService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * The rendition definitions of the configuration, sorted by name. Workers read their `config` here.
     */
    #[Route(
        '/rendition',
        name: 'get-rendition-definition-collection',
        methods: ['GET']
    )]
    public function getRenditionDefinitionCollection(): CollectionResponse
    {
        $currentPage = $this->collectionService->getCurrentPage();
        $page = $this->renditionDefinitionService->list($currentPage, $this->collectionService->getPageSize());
        $totalPages = $this->collectionService->getTotalPages($page['total']);

        return new CollectionResponse([
            'type' => '_RenditionDefinitionCollection',
            'id' => $this->collectionService->getPageLink(),
            'totalRenditionDefinitions' => $page['total'],
            'links' => [
                'first' => $this->collectionService->getPageLink(1),
                'previous' => $currentPage > 1 && $currentPage <= $totalPages ? $this->collectionService->getPageLink($currentPage - 1) : null,
                'next' => $currentPage < $totalPages ? $this->collectionService->getPageLink($currentPage + 1) : null,
                'last' => $this->collectionService->getPageLink($totalPages),
            ],
            'renditionDefinitions' => array_map(
                fn (RenditionDefinitionConfiguration $definition): array => $this->renditionDefinitionService->toResponseArray($definition),
                $page['definitions']
            ),
        ]);
    }
}
