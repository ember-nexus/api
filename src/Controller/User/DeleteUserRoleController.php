<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\UserRoleService;
use App\Type\Response\NoContentResponse;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteUserRoleController extends AbstractController
{
    public function __construct(
        private UserRoleService $userRoleService,
        private AuthProvider $authProvider,
    ) {
    }

    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/user/{userId}/roles/{role}',
        name: 'delete-user-role',
        requirements: [
            'userId' => Regex::UUID_CONTROLLER,
            'role' => '[A-Za-z0-9][A-Za-z0-9_-]*',
        ],
        methods: ['DELETE']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_ROLE_ASSIGN)]
    public function deleteUserRole(string $userId, string $role): NoContentResponse
    {
        $userUuid = Uuid::fromString($userId);
        $this->userRoleService->getUserNodeOrFail($userUuid);
        // same rule as for assigning: roles with capabilities the caller does not hold can not be taken away, either
        $this->userRoleService->assertActorHoldsCapabilitiesOfRole(
            $this->userRoleService->getUserCapabilities($this->authProvider->getUserId()),
            $role
        );

        $this->userRoleService->removeRole(
            $userUuid,
            $role,
            RoleAssignment::issuerFromApiUser($this->authProvider->getUserId())
        );

        return new NoContentResponse();
    }
}
