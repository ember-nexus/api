<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Service\EtagService;
use App\Service\RequestUtilService;
use App\Service\Worker\WorkerService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PatchWorkerController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private EtagService $etagService,
        private RequestUtilService $requestUtilService,
    ) {
    }

    /**
     * Changes parts of a worker with a JSON Merge Patch, e.g. `{"enabled": false}`.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/worker/{idOrName}',
        name: 'patch-worker',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['PATCH']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    #[EndpointSupportsEtag(EtagType::WORKER)]
    public function patchWorker(Request $request, string $idOrName): NoContentResponse
    {
        $this->workerService->patch($idOrName, $this->requestUtilService->getJsonBodyFromRequest($request));

        $response = new NoContentResponse();
        $etag = $this->etagService->refreshCurrentRequestEtag()->getCurrentRequestEtag();
        if (null !== $etag) {
            $response->setEtag($etag->getEtag());
        }

        return $response;
    }
}
