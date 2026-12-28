<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Service\UserRoleService;
use App\Service\Worker\WorkerJobService;
use App\Service\Worker\WorkerService;
use App\Type\Response\JsonResponse;
use App\Type\Response\NoContentResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class PostWorkerNextController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private WorkerJobService $workerJobService,
        private AuthProvider $authProvider,
        private UserRoleService $userRoleService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    /**
     * Hands out the next job of the worker to the user it runs as.
     */
    #[Route(
        '/worker/{idOrName}/next',
        name: 'post-worker-next',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['POST']
    )]
    public function postWorkerNext(string $idOrName): JsonResponse|NoContentResponse
    {
        // a job token is limited to its job, it must not be usable to fetch further ones
        if (null !== $this->authProvider->getJobScope()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Jobs can not be fetched with the token of a job.');
        }
        $userId = $this->authProvider->getUserId();
        if ($this->authProvider->isAnonymous() || $this->userRoleService->isAnonymousUser($userId)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Workers do not run as the anonymous user.');
        }
        $worker = $this->workerService->getOrFail($idOrName);
        if (null === $worker->userId) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('The worker has no user, so nobody can fetch its jobs.');
        }
        if (!$worker->userId->equals($userId)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Only the user which the worker runs as can ask for its jobs.');
        }

        $job = $this->workerJobService->next($worker);

        return null === $job ? new NoContentResponse() : new JsonResponse($job);
    }
}
