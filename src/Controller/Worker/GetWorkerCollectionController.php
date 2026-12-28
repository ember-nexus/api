<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\RequiresCapability;
use App\Service\CollectionService;
use App\Service\Worker\WorkerService;
use App\Type\Response\CollectionResponse;
use App\Type\Worker\WorkerDefinition;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetWorkerCollectionController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * The workers, sorted by name, in the structure of the other collections.
     */
    #[Route(
        '/worker',
        name: 'get-worker-collection',
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    public function getWorkerCollection(): CollectionResponse
    {
        $page = $this->workerService->list($this->collectionService->getCurrentPage(), $this->collectionService->getPageSize());
        $totalPages = $this->collectionService->getTotalPages($page['total']);
        $currentPage = $this->collectionService->getCurrentPage();

        return new CollectionResponse([
            'type' => '_PartialCollection',
            'id' => $this->collectionService->getPageLink(),
            'totalNodes' => $page['total'],
            'links' => [
                'first' => $this->collectionService->getPageLink(1),
                'previous' => $currentPage > 1 && $currentPage <= $totalPages ? $this->collectionService->getPageLink($currentPage - 1) : null,
                'next' => $currentPage < $totalPages ? $this->collectionService->getPageLink($currentPage + 1) : null,
                'last' => $this->collectionService->getPageLink($totalPages),
            ],
            'nodes' => array_map(static fn (WorkerDefinition $definition): array => $definition->toResponseArray(), $page['definitions']),
            'relations' => [],
        ]);
    }
}
