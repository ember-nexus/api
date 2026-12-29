<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Helper\Regex;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ExternalId\ExternalElementCreationService;
use App\Service\RequestUtilService;
use App\Type\AccessType;
use App\Type\ElementType;
use App\Type\RelationElement;
use App\Type\Response\CreatedResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class PostElementController extends AbstractController
{
    public function __construct(
        private ElementAccessGuardService $elementAccessGuardService,
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ElementManager $elementManager,
        private UrlGeneratorInterface $router,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private RequestUtilService $requestUtilService,
        private ExternalElementCreationService $externalElementCreationService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
    ) {
    }

    // `Prefer` belongs to the bulk mode (NDJSON), whose preflight requests resolve to this route
    #[EndpointCorsHeaders(requestHeaders: ['Prefer'], exposedHeaders: ['Location', 'Preference-Applied'])]
    #[EndpointRespectsElementLock(true)]
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/{id}',
        name: 'post-element',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    public function postElement(string $id, Request $request): CreatedResponse
    {
        $parentElementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $parentType = $this->accessChecker->getElementType($parentElementId);

        // a parent which does not exist or can not be read answers 404, a readable parent without create access 403
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentElementId, AccessType::CREATE);

        if (ElementType::NODE !== $parentType) {
            // the user has access to the parent, but it is a relation, not a node - relations can not own nodes
            throw $this->client400BadContentExceptionFactory->createFromTemplate('id', 'id of a node', 'id of a relation');
        }

        $body = $this->requestUtilService->getElementPropertiesFromRequest($request, true);

        if (array_key_exists('start', $body)) {
            // owns-relation can only target nodes
            throw $this->client400BadContentExceptionFactory->createFromTemplate('start', 'non-existent', 'existent');
        }
        if (array_key_exists('end', $body)) {
            // owns-relation can only target nodes
            throw $this->client400BadContentExceptionFactory->createFromTemplate('end', 'non-existent', 'existent');
        }

        if (array_key_exists('externalId', $body)) {
            return new CreatedResponse($this->router->generate('get-element', [
                'id' => $this->externalElementCreationService->create($userId, $body, $parentElementId),
            ]));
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

        $element = $this->createElementFromRawDataService->createElementFromRawData(
            $elementId,
            $type,
            rawData: $rawData
        );
        $this->elementManager->create($element);

        $newNodeOwnsRelation = (new RelationElement())
            ->setId(Uuid::generate())
            ->setType('OWNS')
            ->setStart($parentElementId)
            ->setEnd($element->getId());
        $this->elementManager->create($newNodeOwnsRelation);

        $this->elementManager->flush();

        return new CreatedResponse(
            $this->router->generate(
                'get-element',
                [
                    'id' => $element->getId(),
                ]
            )
        );
    }
}
