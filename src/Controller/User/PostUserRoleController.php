<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\RequiresCapability;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\RequestUtilService;
use App\Service\UserRoleService;
use App\Type\Response\JsonResponse;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PostUserRoleController extends AbstractController
{
    public function __construct(
        private UserRoleService $userRoleService,
        private RequestUtilService $requestUtilService,
        private AuthProvider $authProvider,
    ) {
    }

    #[Route(
        '/user/{userId}/roles',
        name: 'post-user-role',
        requirements: [
            'userId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_ROLE_ASSIGN)]
    public function postUserRole(Request $request, string $userId): JsonResponse
    {
        $userUuid = Uuid::fromString($userId);
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);
        $this->requestUtilService->validateTypeFromBody('RoleAssignment', $body);
        $role = $this->requestUtilService->getStringFromBody('role', $body);

        $this->userRoleService->assertRoleCanBeAssignedToUser($userUuid, $role);
        // users can only hand out roles they hold the capabilities of themselves, otherwise they could escalate
        $this->userRoleService->assertActorHoldsCapabilitiesOfRole(
            $this->userRoleService->getUserCapabilities($this->authProvider->getUserId()),
            $role
        );

        $assignment = $this->userRoleService->assignRole(
            $userUuid,
            $role,
            RoleAssignment::issuerFromApiUser($this->authProvider->getUserId())
        );

        return new JsonResponse(
            ['type' => 'RoleAssignment', ...$assignment->toArray()],
            201
        );
    }
}
