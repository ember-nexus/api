<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Service\Worker\WorkerService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteWorkerController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
    ) {
    }

    /**
     * Deletes the worker and its `RUNS_AS` relation. Jobs which are queued stay in their queues.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/worker/{idOrName}',
        name: 'delete-worker',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['DELETE']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    #[EndpointSupportsEtag(EtagType::WORKER)]
    public function deleteWorker(string $idOrName): NoContentResponse
    {
        $this->workerService->delete($idOrName);

        return new NoContentResponse();
    }
}
