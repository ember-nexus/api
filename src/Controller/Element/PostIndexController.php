<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\ExternalId\ElementReferenceService;
use App\Service\ExternalId\ExternalElementCreationService;
use App\Service\RelationCreationGuardService;
use App\Service\RequestUtilService;
use App\Type\RelationElement;
use App\Type\Response\CreatedResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class PostIndexController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private ElementManager $elementManager,
        private UrlGeneratorInterface $router,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private RelationCreationGuardService $relationCreationGuardService,
        private RequestUtilService $requestUtilService,
        private ElementReferenceService $elementReferenceService,
        private ExternalElementCreationService $externalElementCreationService,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    // `Prefer` belongs to the bulk mode (NDJSON), whose preflight requests resolve to this route
    #[EndpointCorsHeaders(requestHeaders: ['Prefer'], exposedHeaders: ['Location', 'Preference-Applied'])]
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/',
        name: 'post-index',
        methods: ['POST']
    )]
    public function postIndex(Request $request): CreatedResponse
    {
        $userId = $this->authProvider->getUserId();

        if ($this->authProvider->isAnonymous()) {
            $userNode = $this->elementManager->getElement($userId);
            if (null === $userNode) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf('Anonymous user with id %s does not exist.', $userId->toString()));
            }
        }

        $body = $this->requestUtilService->getElementPropertiesFromRequest($request, true);

        if (array_key_exists('externalId', $body)) {
            return $this->createdResponse($this->externalElementCreationService->create($userId, $body, null));
        }

        if (array_key_exists('id', $body)) {
            $elementId = $this->requestUtilService->getUuidFromBody('id', $body);
        } else {
            $elementId = Uuid::generate();
        }

        if (!array_key_exists('type', $body)) {
            throw $this->client400MissingPropertyExceptionFactory->createFromTemplate('type', 'a valid type');
        }
        $type = $this->requestUtilService->getStringFromBody('type', $body);

        $rawData = $this->requestUtilService->getDataFromBody($body);

        $startId = array_key_exists('start', $body) ? $this->elementReferenceService->getFromBody('start', $body) : null;
        $endId = array_key_exists('end', $body) ? $this->elementReferenceService->getFromBody('end', $body) : null;
        $this->relationCreationGuardService->assertMayCreate($userId, $type, $startId, $endId);

        $element = $this->createElementFromRawDataService->createElementFromRawData(
            $elementId,
            $type,
            $startId,
            $endId,
            $rawData
        );
        $this->elementManager->create($element);

        if ($element instanceof NodeElementInterface) {
            $newNodeOwnsRelation = (new RelationElement())
                ->setId(Uuid::generate())
                ->setType('OWNS')
                ->setStart($userId)
                ->setEnd($element->getId());
            $this->elementManager->create($newNodeOwnsRelation);
        }

        $this->elementManager->flush();

        return $this->createdResponse($element->getId());
    }

    private function createdResponse(?Uuid $elementId): CreatedResponse
    {
        return new CreatedResponse($this->router->generate('get-element', ['id' => $elementId]));
    }
}
