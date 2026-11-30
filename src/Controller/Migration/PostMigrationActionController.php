<?php

declare(strict_types=1);

namespace App\Controller\Migration;

use App\Attribute\RequiresCapability;
use App\Helper\Regex;
use App\Service\Schema\MigrationService;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class PostMigrationActionController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
    ) {
    }

    /**
     * Requests that the migration is run in the background; failed migrations are queued again with `retry`.
     */
    #[Route('/migration/{id}/run', name: 'post-migration-run', requirements: ['id' => Regex::UUID_CONTROLLER], methods: ['POST'])]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function run(string $id): NoContentResponse
    {
        $this->migrationService->queue(Uuid::fromString($id));

        return new NoContentResponse();
    }

    #[Route('/migration/{id}/retry', name: 'post-migration-retry', requirements: ['id' => Regex::UUID_CONTROLLER], methods: ['POST'])]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function retry(string $id): NoContentResponse
    {
        $this->migrationService->queue(Uuid::fromString($id));

        return new NoContentResponse();
    }

    /**
     * Cancelled migrations are never run, the database is not changed.
     */
    #[Route('/migration/{id}/cancel', name: 'post-migration-cancel', requirements: ['id' => Regex::UUID_CONTROLLER], methods: ['POST'])]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function cancel(string $id): NoContentResponse
    {
        $this->migrationService->cancel(Uuid::fromString($id));

        return new NoContentResponse();
    }
}
