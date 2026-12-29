<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Helper\JsonMergePatchHelper;
use App\Helper\SchemaTypeNameHelper;
use App\Service\RequestUtilService;
use App\Service\Schema\SchemaDefinitionParser;
use App\Service\Schema\SchemaReadOnlyFieldService;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Schema\SchemaDefinition;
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
        private SchemaReadOnlyFieldService $schemaReadOnlyFieldService,
    ) {
    }

    /**
     * Changes parts of the definition with a JSON Merge Patch, `null` removes a property or the file settings. Like the
     * writes of elements, the response is `204` without body.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/schema/{type}',
        name: 'patch-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['PATCH']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointSupportsEtag(EtagType::SCHEMA)]
    public function patchSchema(Request $request, string $type): NoContentResponse
    {
        $stored = $this->schemaService->getStoredOrFail($type);
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);
        $expectedVersion = $this->schemaReadOnlyFieldService->getExpectedVersion($body);
        $patch = $this->schemaReadOnlyFieldService->withoutReadOnlyFields($body, $type, $stored);
        // merged while the lock of the type is held, with the schema as it is stored then
        $this->schemaService->save(
            $type,
            fn (?SchemaDefinition $current): array => $this->schemaDefinitionParser->parseDefinition(JsonMergePatchHelper::apply(($current ?? $stored)->getDefinitionAsArray(), $patch)),
            expectedVersion: $expectedVersion
        );

        return new NoContentResponse();
    }
}
