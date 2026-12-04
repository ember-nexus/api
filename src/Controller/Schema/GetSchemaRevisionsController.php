<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointSupportsEtag;
use App\Helper\SchemaTypeNameHelper;
use App\Service\CollectionService;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\CollectionResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetSchemaRevisionsController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private CollectionService $collectionService,
    ) {
    }

    /**
     * The revisions of the schema, newest first. Revisions can't be changed, they are normal nodes which are
     * connected to the schema with `HAS_REVISION`.
     */
    #[Route(
        '/schema/{type}/revisions',
        name: 'get-schema-revisions',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::SCHEMA_REVISIONS_COLLECTION)]
    public function getSchemaRevisions(string $type): CollectionResponse
    {
        $schema = $this->schemaService->getStoredOrFail($type, create: false);
        $page = $this->schemaService->listRevisionIds($schema, $this->collectionService->getCurrentPage(), $this->collectionService->getPageSize());

        return $this->collectionService->buildCollectionFromIds($page['ids'], [], $page['total']);
    }
}
