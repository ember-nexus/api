<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\RequiresCapability;
use App\Service\EtagService;
use App\Service\Worker\WorkerService;
use App\Type\EtagType;
use App\Type\Response\JsonResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetWorkerController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private EtagService $etagService,
    ) {
    }

    #[Route(
        '/worker/{idOrName}',
        name: 'get-worker',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    #[EndpointSupportsEtag(EtagType::WORKER)]
    public function getWorker(string $idOrName): JsonResponse
    {
        $response = new JsonResponse($this->workerService->getOrFail($idOrName)->toResponseArray());
        $etag = $this->etagService->getCurrentRequestEtag();
        if (null !== $etag) {
            $response->setEtag($etag->getEtag());
        }

        return $response;
    }
}
