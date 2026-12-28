<?php

declare(strict_types=1);

namespace App\Controller\Job;

use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\RequestUtilService;
use App\Service\Worker\WorkerJobService;
use App\Type\Response\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PostJobFailController extends AbstractController
{
    public function __construct(
        private WorkerJobService $workerJobService,
        private AuthProvider $authProvider,
        private RequestUtilService $requestUtilService,
    ) {
    }

    #[Route(
        '/job/{jobId}/fail',
        name: 'post-job-fail',
        requirements: [
            'jobId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    public function postJobFail(Request $request, string $jobId): JsonResponse
    {
        $scope = $this->workerJobService->assertJobScope($this->authProvider->getJobScope(), $jobId);
        $body = '' === trim($request->getContent()) ? [] : $this->requestUtilService->getJsonBodyFromRequest($request);
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        /** @psalm-suppress MixedAssignment */
        $title = $error['title'] ?? null;
        /** @psalm-suppress MixedAssignment */
        $detail = $error['detail'] ?? null;

        return new JsonResponse($this->workerJobService->fail(
            $scope,
            false !== ($body['retryable'] ?? true),
            is_string($title) ? $title : null,
            is_string($detail) ? $detail : null,
        ));
    }
}
