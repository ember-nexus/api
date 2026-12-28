<?php

declare(strict_types=1);

namespace App\Controller\Worker;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Service\EtagService;
use App\Service\RequestUtilService;
use App\Service\Worker\WorkerService;
use App\Type\EtagType;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

class PutWorkerController extends AbstractController
{
    public function __construct(
        private WorkerService $workerService,
        private EtagService $etagService,
        private RequestUtilService $requestUtilService,
        private RouterInterface $router,
    ) {
    }

    /**
     * Creates or replaces a worker. Optional properties which are missing are reset to their defaults. `user` is
     * required, it creates, replaces (or with `null` removes) the `RUNS_AS` relation.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/worker/{idOrName}',
        name: 'put-worker',
        requirements: [
            'idOrName' => WorkerService::ID_OR_NAME_ROUTE,
        ],
        methods: ['PUT']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_WORKER_DEFINE)]
    #[EndpointSupportsEtag(EtagType::WORKER)]
    #[EndpointCorsHeaders(exposedHeaders: ['Location'])]
    public function putWorker(Request $request, string $idOrName): CreatedResponse|NoContentResponse
    {
        $result = $this->workerService->put($idOrName, $this->requestUtilService->getJsonBodyFromRequest($request));
        $response = $result['created']
            ? new CreatedResponse($this->router->generate('get-worker', ['idOrName' => $result['definition']->id->toString()]))
            : new NoContentResponse();
        // the ETag of the new representation, which the next conditional request has to use
        $request->attributes->set('idOrName', $result['definition']->id->toString());
        $etag = $this->etagService->refreshCurrentRequestEtag()->getCurrentRequestEtag();
        if (null !== $etag) {
            $response->setEtag($etag->getEtag());
        }

        return $response;
    }
}
