<?php

declare(strict_types=1);

namespace App\Controller\Migration;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\RequiresCapability;
use App\Service\CollectionService;
use App\Service\Schema\MigrationService;
use App\Type\EtagType;
use App\Type\Response\CollectionResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetMigrationCollectionController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * The migrations of all schemas, newest first.
     */
    #[Route(
        '/migration',
        name: 'get-migration-collection',
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::MIGRATION_COLLECTION)]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function getMigrationCollection(): CollectionResponse
    {
        $page = $this->migrationService->listIds($this->collectionService->getCurrentPage(), $this->collectionService->getPageSize());

        return $this->collectionService->buildCollectionFromIds($page['ids'], [], $page['total']);
    }
}
