<?php

declare(strict_types=1);

namespace App\Controller\Job;

use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\RequestUtilService;
use App\Service\Worker\WorkerJobService;
use App\Type\Response\NoContentResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PostJobDeclineController extends AbstractController
{
    public function __construct(
        private WorkerJobService $workerJobService,
        private AuthProvider $authProvider,
        private RequestUtilService $requestUtilService,
    ) {
    }

    #[Route(
        '/job/{jobId}/decline',
        name: 'post-job-decline',
        requirements: [
            'jobId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    public function postJobDecline(Request $request, string $jobId): NoContentResponse
    {
        $scope = $this->workerJobService->assertJobScope($this->authProvider->getJobScope(), $jobId);
        $body = '' === trim($request->getContent()) ? [] : $this->requestUtilService->getJsonBodyFromRequest($request);
        /** @psalm-suppress MixedAssignment */
        $reason = $body['reason'] ?? null;
        $this->workerJobService->decline($scope, is_string($reason) ? $reason : null);

        return new NoContentResponse();
    }
}
