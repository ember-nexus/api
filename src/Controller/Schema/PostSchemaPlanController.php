<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\RequiresCapability;
use App\Helper\SchemaTypeNameHelper;
use App\Service\Schema\MigrationService;
use App\Type\Response\JsonResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class PostSchemaPlanController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
    ) {
    }

    /**
     * Shows what a migration of the type would change in the database right now, without creating one.
     */
    #[Route('/schema/{type}/plan', name: 'post-schema-plan', requirements: ['type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT], methods: ['POST'])]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function postSchemaPlan(string $type): JsonResponse
    {
        return new JsonResponse([
            'type' => '_SchemaPlan',
            'schema' => $type,
            'steps' => array_map(
                static fn (array $step): array => ['target' => $step['target'] ?? 'neo4j', 'action' => $step['action'], 'name' => $step['name'], 'description' => $step['description']],
                $this->migrationService->plan($type)
            ),
        ]);
    }
}
