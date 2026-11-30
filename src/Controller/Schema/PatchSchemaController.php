<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\RequiresCapability;
use App\Helper\JsonMergePatchHelper;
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

class PatchSchemaController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private SchemaDefinitionParser $schemaDefinitionParser,
        private RequestUtilService $requestUtilService,
        private ElementResponseService $elementResponseService,
    ) {
    }

    /**
     * Changes parts of the definition with a JSON Merge Patch, `null` removes a property or the file settings.
     */
    #[Route(
        '/schema/{type}',
        name: 'patch-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['PATCH']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    public function patchSchema(Request $request, string $type): ElementResponse
    {
        $patch = $this->requestUtilService->getJsonBodyFromRequest($request);
        $current = $this->schemaService->getStoredOrFail($type)->getDefinitionAsArray();
        $merged = JsonMergePatchHelper::apply($current, $patch);
        $schema = $this->schemaService->save($type, $this->schemaDefinitionParser->parseDefinition($merged));

        return $this->elementResponseService->buildElementResponseFromId($this->schemaService->getIdOrFail($schema->getName()));
    }
}
