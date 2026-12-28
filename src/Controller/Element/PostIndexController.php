<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Contract\NodeElementInterface;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\Lock\ElementLockGuardService;
use App\Service\ManagedNodeAccessService;
use App\Service\RequestUtilService;
use App\Type\AccessType;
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
        private ElementAccessGuardService $elementAccessGuardService,
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ElementManager $elementManager,
        private UrlGeneratorInterface $router,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
        private RequestUtilService $requestUtilService,
        private ManagedNodeAccessService $managedNodeAccessService,
        private ElementLockGuardService $elementLockGuardService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    #[EndpointCorsHeaders(exposedHeaders: ['Location'])]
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

        $startId = null;
        if (array_key_exists('start', $body)) {
            $startId = $this->requestUtilService->getUuidFromBody('start', $body);
            $startElement = $this->elementManager->getElementOrFail($startId);
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $startId, $this->accessGrantingRelationGuardService->getRequiredAccessTypeOnStartNode($type));
            if (!($startElement instanceof NodeElementInterface)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('start', 'id of a node', 'id of a relation');
            }
            // an `OWNS` relation adds a member to the start node, which a locked folder does not accept
            if ('OWNS' === $type && in_array($startElement->getLabel(), ['File', 'Folder'], true)) {
                $this->elementLockGuardService->assertNotLocked($startId);
            }
        }

        $endId = null;
        if (array_key_exists('end', $body)) {
            $endId = $this->requestUtilService->getUuidFromBody('end', $body);
            $endElement = $this->elementManager->getElementOrFail($endId);
            if (!$this->accessChecker->hasAccessToElement($userId, $endId, AccessType::READ) && !$this->managedNodeAccessService->holdsCapabilityOverNode($endId)) {
                throw $this->client404NotFoundExceptionFactory->createFromTemplate();
            }
            if (!($endElement instanceof NodeElementInterface)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('end', 'id of a node', 'id of a relation');
            }
        }

        if (null !== $endId) {
            $this->accessGrantingRelationGuardService->assertMayCreate($userId, $type, $endId, $startId);
        }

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
