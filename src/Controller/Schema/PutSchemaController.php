<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\RequiresCapability;
use App\Helper\SchemaTypeNameHelper;
use App\Service\ElementResponseService;
use App\Service\RequestUtilService;
use App\Service\Schema\SchemaDefinitionParser;
use App\Service\Schema\SchemaService;
use App\Type\Response\ElementResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PutSchemaController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private SchemaDefinitionParser $schemaDefinitionParser,
        private RequestUtilService $requestUtilService,
        private ElementResponseService $elementResponseService,
    ) {
    }

    /**
     * Replaces the definition of the schema of the type; the schema is created if it does not exist yet, which is how
     * the schema of a type can be defined before its first element is written.
     */
    #[Route(
        '/schema/{type}',
        name: 'put-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['PUT']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function putSchema(Request $request, string $type): ElementResponse
    {
        $definition = $this->schemaDefinitionParser->parseDefinition($this->requestUtilService->getJsonBodyFromRequest($request));
        $existed = null !== $this->schemaService->getStored($type);
        $schema = $this->schemaService->save($type, $definition);

        $response = $this->elementResponseService->buildElementResponseFromId($this->schemaService->getIdOrFail($schema->getName()));
        $response->setStatusCode($existed ? 200 : 201);

        return $response;
    }
}
