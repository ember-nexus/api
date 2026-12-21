<?php

declare(strict_types=1);

namespace App\Controller\Job;

use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\Worker\WorkerJobService;
use App\Type\Response\NoContentResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class PostJobCompleteController extends AbstractController
{
    public function __construct(
        private WorkerJobService $workerJobService,
        private AuthProvider $authProvider,
    ) {
    }

    /**
     * Finishes the job. The request has no body, workers keep their own logs.
     */
    #[Route(
        '/job/{jobId}/complete',
        name: 'post-job-complete',
        requirements: [
            'jobId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    public function postJobComplete(string $jobId): NoContentResponse
    {
        $this->workerJobService->complete($this->workerJobService->assertJobScope($this->authProvider->getJobScope(), $jobId));

        return new NoContentResponse();
    }
}
