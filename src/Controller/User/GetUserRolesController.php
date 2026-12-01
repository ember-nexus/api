<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\RequiresCapability;
use App\Helper\Regex;
use App\Service\UserRoleService;
use App\Type\Response\JsonResponse;
use App\Type\RoleAssignment;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetUserRolesController extends AbstractController
{
    public function __construct(
        private UserRoleService $userRoleService,
    ) {
    }

    #[Route(
        '/user/{userId}/roles',
        name: 'get-user-roles',
        requirements: [
            'userId' => Regex::UUID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_ROLE_ASSIGN)]
    public function getUserRoles(string $userId): JsonResponse
    {
        $userUuid = Uuid::fromString($userId);
        $this->userRoleService->getUserNodeOrFail($userUuid);

        return new JsonResponse([
            'type' => '_RoleAssignmentCollection',
            'roles' => array_map(
                static fn (RoleAssignment $assignment): array => $assignment->toArray(),
                $this->userRoleService->getAssignments($userUuid)
            ),
            'capabilities' => $this->userRoleService->getUserCapabilities($userUuid)->toList(),
        ]);
    }
}
