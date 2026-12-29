<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\Regex;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementAccessListService;
use App\Service\ElementTypeService;
use App\Type\AccessType;
use App\Type\Response\JsonResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use function Safe\preg_match;

class GetElementAccessController extends AbstractController
{
    public function __construct(
        private ElementAccessListService $elementAccessListService,
        private ElementTypeService $elementTypeService,
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ParameterBagInterface $bag,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[Route(
        '/{id}/access',
        name: 'get-element-access',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    public function getElementAccess(Request $request, string $id): JsonResponse
    {
        $elementId = Uuid::fromString($id);
        $callerId = $this->authProvider->getUserId();

        if (!$this->accessChecker->hasAccessToElement($callerId, $elementId, AccessType::READ)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $principalId = $this->getPrincipalId($request, $callerId);

        $path = $request->getPathInfo();
        if (null !== $principalId) {
            $path .= '?principal='.rawurlencode($request->query->getString('principal'));
        }

        return new JsonResponse($this->elementAccessListService->getAccess($callerId, $elementId, $principalId)->toArray($path));
    }

    /**
     * The principal is either `me` (the caller), or the id of a user or group which the caller can see.
     */
    private function getPrincipalId(Request $request, Uuid $callerId): ?Uuid
    {
        if (!$request->query->has('principal')) {
            return null;
        }
        $rawPrincipal = $request->query->all()['principal'] ?? null;
        if (!is_string($rawPrincipal)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Query parameter "principal" must be a string.');
        }
        if ('me' === $rawPrincipal) {
            return $callerId;
        }
        if (1 !== preg_match(Regex::UUID, $rawPrincipal)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Query parameter "principal" must be "me" or the id of a user or group.');
        }
        $principalId = Uuid::fromString($rawPrincipal);
        $label = $this->elementTypeService->resolveNodeLabel($principalId);
        if (!in_array($label, ['User', 'Group'], true)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        $anonymousUserId = $this->bag->get('anonymousUserUUID');
        if (!is_string($anonymousUserId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('anonymousUserUUID must be set to a valid UUID');
        }
        $isAnonymousUser = $principalId->toString() === $anonymousUserId;
        if (!$isAnonymousUser && !$this->accessChecker->hasAccessToElement($callerId, $principalId, AccessType::READ)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $principalId;
    }
}
