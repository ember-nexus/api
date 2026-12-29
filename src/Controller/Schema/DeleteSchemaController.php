<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Helper\SchemaTypeNameHelper;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class DeleteSchemaController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
    ) {
    }

    /**
     * Removes everything which was defined for the type, it falls back to `auto` (or to the built-in definition for
     * built-in types). Existing elements are not touched and every type keeps its schema node, so the schema is
     * not deleted but reset.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/schema/{type}',
        name: 'delete-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['DELETE']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointSupportsEtag(EtagType::SCHEMA)]
    public function deleteSchema(string $type): NoContentResponse
    {
        $this->schemaService->getStoredOrFail($type);
        $this->schemaService->resetToDefault($type);

        return new NoContentResponse();
    }
}
