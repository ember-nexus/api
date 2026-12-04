<?php

declare(strict_types=1);

namespace App\Service\Schema\Backend;

use App\Contract\SchemaBackendInterface;
use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Service\Schema\ElasticsearchMigrationService;
use App\Service\Schema\ServerVersionService;
use App\Type\Schema\SchemaDefinition;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(priority: 10)]
class ElasticsearchSchemaBackend implements SchemaBackendInterface
{
    public function __construct(
        private ElasticsearchMigrationPlanner $elasticsearchMigrationPlanner,
        private ElasticsearchMigrationService $elasticsearchMigrationService,
        private ServerVersionService $serverVersionService,
    ) {
    }

    public function getTarget(): string
    {
        return ElasticsearchMigrationPlanner::TARGET;
    }

    public function plan(SchemaDefinition $schema): array
    {
        return $this->elasticsearchMigrationPlanner->plan(
            $schema,
            $this->elasticsearchMigrationService->getElasticsearchProperties($this->elasticsearchMigrationPlanner->getIndexName($schema)),
            $this->serverVersionService->getElasticsearchVersion(),
            $this->elasticsearchMigrationService->getElasticsearchDynamicTemplates($this->elasticsearchMigrationPlanner->getIndexName($schema))
        );
    }

    public function isAdditive(array $step): bool
    {
        return in_array($step['action'] ?? null, [ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING], true);
    }

    public function execute(array $step): void
    {
        $this->elasticsearchMigrationService->execute($step);
    }

    public function findSchemaProblems(SchemaDefinition $schema): array
    {
        return $this->elasticsearchMigrationPlanner->findLimitViolations($schema);
    }

    public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
    {
        // the search is secondary, it follows the primary databases
        return false;
    }
}
