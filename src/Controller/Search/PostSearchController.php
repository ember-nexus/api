<?php

declare(strict_types=1);

namespace App\Controller\Search;

use App\Attribute\EndpointCanBeUsedByReadonlyAnonymousUser;
use App\Attribute\EndpointSupportsGeometryPreference;
use App\Service\RequestUtilService;
use App\Service\Search\SearchPipelineService;
use App\Type\Response\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PostSearchController extends AbstractController
{
    public function __construct(
        private SearchPipelineService $searchPipelineService,
        private RequestUtilService $requestUtilService,
    ) {
    }

    #[Route(
        '/search',
        name: 'post-search',
        methods: ['POST']
    )]
    #[EndpointCanBeUsedByReadonlyAnonymousUser]
    #[EndpointSupportsGeometryPreference]
    public function postSearch(Request $request): JsonResponse
    {
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);

        $debug = $this->searchPipelineService->parseDebug($body);
        $globalParameters = $this->searchPipelineService->parseGlobalParameters($body);
        $steps = $this->searchPipelineService->parseSteps($body);

        $result = $this->searchPipelineService->run($steps, $globalParameters);

        $responseObject = [
            'type' => '_SearchResultResponse',
            'results' => $result['results'],
            'debug' => $result['debug'],
        ];
        if (!$debug) {
            unset($responseObject['debug']);
        }

        return new JsonResponse($responseObject);
    }
}
