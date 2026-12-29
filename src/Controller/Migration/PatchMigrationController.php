<?php

declare(strict_types=1);

namespace App\Controller\Migration;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Attribute\RequiresCapability;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\Regex;
use App\Service\RequestUtilService;
use App\Service\Schema\MigrationService;
use App\Type\EtagType;
use App\Type\Response\NoContentResponse;
use App\Type\Schema\MigrationStatus;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class PatchMigrationController extends AbstractController
{
    public function __construct(
        private MigrationService $migrationService,
        private RequestUtilService $requestUtilService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * Changes the status of a migration, the only property which clients set:
     *
     * - `queued`: the migration is run in the background, from `pending` (run) or `failed` (retry, the steps which
     *   already succeeded are skipped),
     * - `cancelled`: the migration is never run, from `pending`, `queued` or `failed`.
     *
     * Every other transition is answered with `409`, the server moves a queued migration on to `running`, `succeeded`
     * or `failed`.
     */
    #[EndpointSupportsIdempotencyKey]
    #[Route(
        '/migration/{id}',
        name: 'patch-migration',
        requirements: [
            'id' => Regex::UUID_CONTROLLER,
        ],
        methods: ['PATCH']
    )]
    #[RequiresCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)]
    #[EndpointSupportsEtag(EtagType::MIGRATION)]
    public function patchMigration(string $id, Request $request): NoContentResponse
    {
        $body = $this->requestUtilService->getJsonBodyFromRequest($request);
        $unknown = array_diff(array_map('strval', array_keys($body)), ['status']);
        if ([] !== $unknown) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('%s: only the status of a migration can be changed, everything else is set by the API.', implode(', ', $unknown)));
        }
        /** @psalm-suppress MixedAssignment */
        $status = $body['status'] ?? null;
        $migrationId = Uuid::fromString($id);
        match ($status) {
            MigrationStatus::QUEUED->value => $this->migrationService->queue($migrationId),
            MigrationStatus::CANCELLED->value => $this->migrationService->cancel($migrationId),
            default => throw $this->client400BadContentExceptionFactory->createFromTemplate('status', "'queued' or 'cancelled'", $status),
        };

        return new NoContentResponse();
    }
}
