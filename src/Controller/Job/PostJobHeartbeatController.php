<?php

declare(strict_types=1);

namespace App\Controller\Job;

use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\Worker\WorkerJobService;
use App\Type\Response\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class PostJobHeartbeatController extends AbstractController
{
    public function __construct(
        private WorkerJobService $workerJobService,
        private AuthProvider $authProvider,
    ) {
    }

    #[Route(
        '/job/{jobId}/heartbeat',
        name: 'post-job-heartbeat',
        requirements: [
            'jobId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    public function postJobHeartbeat(string $jobId): JsonResponse
    {
        $scope = $this->workerJobService->assertJobScope($this->authProvider->getJobScope(), $jobId);

        return new JsonResponse($this->workerJobService->heartbeat($scope));
    }
}
