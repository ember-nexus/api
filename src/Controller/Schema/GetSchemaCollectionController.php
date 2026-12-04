<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointSupportsEtag;
use App\Service\CollectionService;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\CollectionResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetSchemaCollectionController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * Everybody can read the schemas; the internal parts of them are only part of the response for tokens with the
     * capability `schema.manage`. Searching and filtering the schemas is a job of the search endpoint.
     */
    #[Route(
        '/schema',
        name: 'get-schema-collection',
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::SCHEMA_COLLECTION)]
    public function getSchemaCollection(): CollectionResponse
    {
        $page = $this->schemaService->listIds($this->collectionService->getCurrentPage(), $this->collectionService->getPageSize());

        return $this->collectionService->buildCollectionFromIds($page['ids'], [], $page['total']);
    }
}
