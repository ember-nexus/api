<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\RequiresCapability;
use App\Service\Worker\WorkerMetricsService;
use App\Service\Worker\WorkerService;
use App\Type\Response\JsonResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetWorkerQueueController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private WorkerMetricsService $workerMetricsService,
    ) {
    }

    /**
     * The state of the queues of the worker: waiting jobs by priority, dead letters, jobs in progress and the counters
     * of the outcomes of jobs. The numbers are approximate.
     */
    #[Route(
        '/worker/{idOrName}/queue',
        name: 'get-worker-queue',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    public function getWorkerQueue(string $idOrName): JsonResponse
    {
        $worker = $this->workerService->getOrFail($idOrName);
        $metrics = $this->workerMetricsService->get($worker->id->toString());

        return new JsonResponse([
            'type' => '_WorkerQueue',
            'worker' => $worker->id->toString(),
            'queued' => $metrics['queue'],
            'inProgress' => $metrics['inProgress'],
            'locked' => $metrics['locked'],
            'dead' => $metrics['dead'],
            'jobs' => $metrics['jobs'],
            'countedSince' => $metrics['countedSince'],
        ]);
    }
}
