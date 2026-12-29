<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Contract\RelationElementInterface;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\AccessGrantingRelationGuardService;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\RequestUtilService;
use App\Service\ResetElementPropertiesService;
use App\Service\UpdateElementFromRawDataService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PutElementController extends AbstractController
{
    public function __construct(
        private ElementManager $elementManager,
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private UpdateElementFromRawDataService $updateElementFromRawDataService,
        private ResetElementPropertiesService $resetElementPropertiesService,
        private RequestUtilService $requestUtilService,
        private AccessGrantingRelationGuardService $accessGrantingRelationGuardService,
    ) {
    }

    #[EndpointRespectsElementLock(true)]
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/{id}',
        name: 'put-element',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['PUT']
    )]
    #[EndpointSupportsEtag(EtagType::ELEMENT)]
    public function putElement(string $id, Request $request): NoContentResponse
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::UPDATE);

        $element = $this->elementManager->getElementOrFail($elementId);
        if ($element instanceof RelationElementInterface) {
            $this->accessGrantingRelationGuardService->assertMayModify($userId, $element);
        }

        $rawData = $this->requestUtilService->getElementPropertiesFromRequest($request);

        // rules have to see the stored state as `previous`, not the reset one
        $previousProperties = $element->getProperties();
        $element = $this->resetElementPropertiesService->resetElementProperties($element);
        $element = $this->updateElementFromRawDataService->updateElementFromRawData($element, $rawData, $previousProperties);

        $this->elementManager->merge($element);
        $this->elementManager->flush();

        return new NoContentResponse();
    }
}
