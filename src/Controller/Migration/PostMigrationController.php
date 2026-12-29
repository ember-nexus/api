<?php

declare(strict_types=1);

namespace App\Controller\Migration;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\Regex;
use App\Service\RequestUtilService;
use App\Service\Schema\MigrationService;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

use function Safe\preg_match;

class PostMigrationController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
        private RequestUtilService $requestUtilService,
        private RouterInterface $router,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * Generates a migration which applies the current schema of a type to the database. The migration is only created,
     * running it has to be requested with `PATCH /migration/<id>` and `{"status": "queued"}`. Answers with `204` if the database is up to date.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/migration',
        name: 'post-migration',
        methods: ['POST']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointCorsHeaders(exposedHeaders: ['Location'])]
    public function postMigration(Request $request): CreatedResponse|NoContentResponse
    {
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);
        $schema = $this->requestUtilService->getStringFromBody('schemaName', $body);
        if (1 !== preg_match(Regex::TYPE, $schema)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('schemaName', 'name of a type', $schema);
        }
        $id = $this->migrationService->generate($schema);
        if (null === $id) {
            return new NoContentResponse();
        }

        return new CreatedResponse($this->router->generate('get-migration', ['id' => $id->toString()]));
    }
}
