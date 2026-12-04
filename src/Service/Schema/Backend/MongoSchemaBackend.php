<?php

declare(strict_types=1);

namespace App\Service\Schema\Backend;

use App\Contract\SchemaBackendInterface;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\MongoMigrationService;
use App\Type\Schema\SchemaDefinition;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(priority: 20)]
class MongoSchemaBackend implements SchemaBackendInterface
{
    public function __construct(
        private MongoMigrationPlanner $mongoMigrationPlanner,
        private MongoMigrationService $mongoMigrationService,
        private StorageLayoutService $storageLayoutService,
    ) {
    }

    public function getTarget(): string
    {
        return MongoMigrationPlanner::TARGET;
    }

    public function plan(SchemaDefinition $schema): array
    {
        return $this->mongoMigrationPlanner->plan($schema, $this->mongoMigrationService->getMongoCollection($schema->getName()), $this->storageLayoutService->getLayout($schema->getName()));
    }

    public function isAdditive(array $step): bool
    {
        // index builds can take long and stay migration work, removing a validator is a decision
        return in_array($step['action'] ?? null, [MongoMigrationPlanner::ACTION_CREATE_COLLECTION, MongoMigrationPlanner::ACTION_UPDATE_VALIDATOR], true);
    }

    public function execute(array $step): void
    {
        $this->mongoMigrationService->execute($step);
    }

    public function findSchemaProblems(SchemaDefinition $schema): array
    {
        return [];
    }

    public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
    {
        return $this->mongoMigrationService->hasDocuments($schema->getName(), $property);
    }
}
