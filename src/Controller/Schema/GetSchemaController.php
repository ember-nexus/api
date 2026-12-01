<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointSupportsEtag;
use App\Helper\SchemaTypeNameHelper;
use App\Service\ElementResponseService;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\ElementResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

class GetSchemaController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private ElementResponseService $elementResponseService,
    ) {
    }

    #[Route(
        '/schema/{type}',
        name: 'get-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::SCHEMA)]
    public function getSchema(string $type): ElementResponse
    {
        return $this->elementResponseService->buildElementResponseFromId($this->schemaService->getIdOrFail($type, create: false));
    }
}
