<?php

declare(strict_types=1);

namespace App\Controller\Schema;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Helper\SchemaTypeNameHelper;
use App\Service\RequestUtilService;
use App\Service\Schema\SchemaDefinitionParser;
use App\Service\Schema\SchemaReadOnlyFieldService;
use App\Service\Schema\SchemaService;
use App\Type\EtagType;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

class PutSchemaController extends AbstractController
{
    public function __construct(
        private SchemaService $schemaService,
        private SchemaDefinitionParser $schemaDefinitionParser,
        private RequestUtilService $requestUtilService,
        private RouterInterface $router,
        private SchemaReadOnlyFieldService $schemaReadOnlyFieldService,
    ) {
    }

    /**
     * Replaces the definition of the schema of the type; the schema is created if it does not exist yet, which is how
     * the schema of a type can be defined before its first element is written. Like the writes of elements, the
     * response has no body: `201` with the URL of the schema if it was created, `204` otherwise.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/schema/{type}',
        name: 'put-schema',
        requirements: [
            'type' => SchemaTypeNameHelper::ROUTE_REQUIREMENT,
        ],
        methods: ['PUT']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointSupportsEtag(EtagType::SCHEMA)]
    #[EndpointCorsHeaders(exposedHeaders: ['Location'])]
    public function putSchema(Request $request, string $type): CreatedResponse|NoContentResponse
    {
        $stored = $this->schemaService->getStored($type);
        $rawBody = $this->requestUtilService->getJsonBodyFromRequest($request);
        $expectedVersion = $this->schemaReadOnlyFieldService->getExpectedVersion($rawBody);
        $body = $this->schemaReadOnlyFieldService->withoutReadOnlyFields($rawBody, $type, $stored);
        $schema = $this->schemaService->save($type, $this->schemaDefinitionParser->parseDefinition($body), expectedVersion: $expectedVersion);

        if (null !== $stored) {
            return new NoContentResponse();
        }

        return new CreatedResponse($this->router->generate('get-schema', ['type' => $schema->getName()]));
    }
}
