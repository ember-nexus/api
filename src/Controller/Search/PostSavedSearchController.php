<?php

declare(strict_types=1);

namespace App\Controller\Search;

use App\Attribute\EndpointCanBeUsedByReadonlyAnonymousUser;
use App\Attribute\EndpointSupportsGeometryPreference;
use App\EventSystem\ElementPropertyChange\EventListener\SavedSearchElementPropertyChangeEventListener;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Helper\Regex;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Service\RequestContentService;
use App\Service\RequestUtilService;
use App\Service\Search\SavedSearchQueryValidationService;
use App\Service\Search\SearchPipelineService;
use App\Type\AccessType;
use App\Type\Response\JsonResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Runs the pipeline of a `SavedSearch` as the current user, see {@see SearchPipelineService}.
 *
 * Running it needs execute access, which is independent of read access: whoever may run a search does not have to see
 * its query. Without read access the debug output is disabled, as it would reveal the query, and failures are answered
 * without details for the same reason.
 */
class PostSavedSearchController extends AbstractController
{
    public function __construct(
        private SearchPipelineService $searchPipelineService,
        private SavedSearchQueryValidationService $savedSearchQueryValidationService,
        private RequestUtilService $requestUtilService,
        private RequestContentService $requestContentService,
        private ElementTypeService $elementTypeService,
        private ElementManager $elementManager,
        private AccessChecker $accessChecker,
        private AuthProvider $authProvider,
        private Client400ForbiddenPropertyExceptionFactory $client400ForbiddenPropertyExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    #[Route(
        '/search/{id}',
        name: 'post-saved-search',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    #[EndpointCanBeUsedByReadonlyAnonymousUser]
    #[EndpointSupportsGeometryPreference]
    public function postSavedSearch(Request $request, string $id): JsonResponse
    {
        $searchId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        // other elements are not executable, for the caller they do not exist as saved search
        if (SavedSearchElementPropertyChangeEventListener::LABEL !== $this->elementTypeService->resolveNodeLabel($searchId)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        $canRead = $this->accessChecker->hasAccessToElement($userId, $searchId, AccessType::READ);
        if (!$this->accessChecker->hasAccessToElement($userId, $searchId, AccessType::EXECUTE)) {
            if (!$canRead) {
                throw $this->client404NotFoundExceptionFactory->createFromTemplate();
            }
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Running a saved search requires execute access to it.');
        }

        $body = $this->getBody($request);
        if (array_key_exists('steps', $body)) {
            // the pipeline is the one of the saved search, it can not be changed per request
            throw $this->client400ForbiddenPropertyExceptionFactory->createFromTemplate('steps');
        }
        $debug = $this->searchPipelineService->parseDebug($body) && $canRead;
        $callerParameters = $this->searchPipelineService->parseGlobalParameters($body);

        $node = $this->elementManager->getNode($searchId);
        if (null === $node) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate(); // @codeCoverageIgnore
        }
        /** @psalm-suppress MixedAssignment */
        $query = $node->getProperties()[SavedSearchElementPropertyChangeEventListener::QUERY_PROPERTY] ?? null;
        // MongoDB hands out documents and lists as BSON objects, the pipeline works with plain arrays
        $pipeline = $this->savedSearchQueryValidationService->validate(is_array($query) || is_object($query) ? \Safe\json_decode(\Safe\json_encode($query), true) : $query);

        // stored parameters are defaults, parameters of a step stay fixed as they are applied last by the pipeline
        $result = $this->searchPipelineService->run($pipeline['steps'], [...$pipeline['parameters'], ...$callerParameters], $canRead);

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

    /**
     * @return array<string, mixed>
     */
    private function getBody(Request $request): array
    {
        if ('' === trim($this->requestContentService->getContent($request))) {
            return [];
        }

        return $this->requestUtilService->getJsonBodyFromRequest($request);
    }
}
