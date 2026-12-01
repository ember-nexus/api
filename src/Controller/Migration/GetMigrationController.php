<?php

declare(strict_types=1);

namespace App\Controller\Migration;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\RequiresCapability;
use App\Helper\Regex;
use App\Service\ElementResponseService;
use App\Service\Schema\MigrationService;
use App\Type\EtagType;
use App\Type\Response\ElementResponse;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetMigrationController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
        private ElementResponseService $elementResponseService,
    ) {
    }

    #[Route(
        '/migration/{id}',
        name: 'get-migration',
        requirements: [
            'id' => Regex::UUID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointSupportsEtag(EtagType::MIGRATION)]
    public function getMigration(string $id): ElementResponse
    {
        $migrationId = Uuid::fromString($id);
        $this->migrationService->assertMigrationExists($migrationId);

        return $this->elementResponseService->buildElementResponseFromId($migrationId);
    }
}
