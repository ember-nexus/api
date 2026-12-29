<?php

declare(strict_types=1);

namespace App\Controller\Rendition;

use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\CollectionService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\Rendition\RenditionService;
use App\Type\AccessType;
use App\Type\Response\CollectionResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetElementRenditionCollectionController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementManager $elementManager,
        private RenditionService $renditionService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * The renditions which exist for the element, sorted by name; definitions without rendition are not listed.
     */
    #[Route(
        '/{id}/rendition',
        name: 'get-element-rendition-collection',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    public function getElementRenditionCollection(string $id): CollectionResponse
    {
        $elementId = Uuid::fromString($id);
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $elementId, AccessType::READ);

        $element = $this->elementManager->getElementOrFail($elementId);
        $metadata = $this->renditionService->getMetadata($element);
        $sourceHash = $this->renditionService->getSourceHash($element);

        $currentPage = $this->collectionService->getCurrentPage();
        $pageSize = $this->collectionService->getPageSize();
        $total = count($metadata);
        $totalPages = $this->collectionService->getTotalPages($total);
        $renditions = [];
        foreach (array_slice($metadata, max(0, $currentPage - 1) * $pageSize, $pageSize, true) as $name => $entry) {
            $renditions[] = $this->renditionService->toResponseArray($name, $entry, $sourceHash);
        }

        return new CollectionResponse([
            'type' => '_RenditionCollection',
            'id' => $this->collectionService->getPageLink(),
            'totalRenditions' => $total,
            'links' => [
                'first' => $this->collectionService->getPageLink(1),
                'previous' => $currentPage > 1 && $currentPage <= $totalPages ? $this->collectionService->getPageLink($currentPage - 1) : null,
                'next' => $currentPage < $totalPages ? $this->collectionService->getPageLink($currentPage + 1) : null,
                'last' => $this->collectionService->getPageLink($totalPages),
            ],
            'renditions' => $renditions,
        ]);
    }
}
