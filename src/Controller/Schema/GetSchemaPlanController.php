<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\RequiresCapability;
use App\Helper\SchemaTypeNameHelper;
use App\Service\Schema\MigrationService;
use App\Service\Schema\SchemaService;
use App\Type\Response\JsonResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetSchemaPlanController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
        private SchemaService $schemaService,
    ) {
    }

    /**
     * Shows what a migration of the type would change in the database right now, without creating one.
     */
    #[Route(
        '/schema/{type}/plan',
        name: 'get-schema-plan',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function getSchemaPlan(string $type): JsonResponse
    {
        $schema = $this->schemaService->getStoredOrFail($type, create: false);

        // a migration which is not stored: the same names as a migration, the steps without the state of a run
        return new JsonResponse([
            'type' => '_MigrationPlan',
            'schemaName' => $schema->getName(),
            'kind' => $schema->getKind()->value,
            'schemaVersion' => $schema->getVersion(),
            'steps' => $this->migrationService->planAsPreviewSteps($type),
        ]);
    }
}
