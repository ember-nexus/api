<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema\Backend;

use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\Backend\MongoSchemaBackend;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\MongoMigrationService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\StorageLayout;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(MongoSchemaBackend::class)]
class MongoSchemaBackendTest extends TestCase
{
    use ProphecyTrait;

    private function schema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]]);
    }

    private function layouts(SchemaDefinition $schema): StorageLayoutService
    {
        $layouts = $this->prophesize(StorageLayoutService::class);
        $layouts->getLayout('Book')->willReturn(new StorageLayout($schema->getProperties()));

        return $layouts->reveal();
    }

    public function testTargetIsMongodb(): void
    {
        $backend = new MongoSchemaBackend(new MongoMigrationPlanner(), $this->prophesize(MongoMigrationService::class)->reveal(), $this->prophesize(StorageLayoutService::class)->reveal());

        $this->assertSame('mongodb', $backend->getTarget());
    }

    public function testMissingCollectionsAreCreated(): void
    {
        $service = $this->prophesize(MongoMigrationService::class);
        $service->getMongoCollection('Book')->willReturn(null);

        $steps = (new MongoSchemaBackend(new MongoMigrationPlanner(), $service->reveal(), $this->layouts($this->schema())))->plan($this->schema());

        $this->assertSame([MongoMigrationPlanner::ACTION_CREATE_COLLECTION], array_column($steps, 'action'));
    }

    public function testUpToDateCollectionsNeedNoSteps(): void
    {
        $planner = new MongoMigrationPlanner();
        $service = $this->prophesize(MongoMigrationService::class);
        $service->getMongoCollection('Book')->willReturn(['validator' => $planner->buildValidator($this->schema()), 'indexes' => []]);

        $this->assertSame([], (new MongoSchemaBackend($planner, $service->reveal(), $this->layouts($this->schema())))->plan($this->schema()));
    }

    public function testExecuteIsDelegatedToTheService(): void
    {
        $step = ['target' => 'mongodb', 'statement' => '{}'];
        $service = $this->prophesize(MongoMigrationService::class);
        $service->execute($step)->shouldBeCalledOnce();

        (new MongoSchemaBackend(new MongoMigrationPlanner(), $service->reveal(), $this->prophesize(StorageLayoutService::class)->reveal()))->execute($step);
    }

    public function testStoredValuesAreAskedFromTheCollectionOfTheType(): void
    {
        $service = $this->prophesize(MongoMigrationService::class);
        $service->hasDocuments('Book', 'meta')->willReturn(true);
        $service->hasDocuments('Book', null)->willReturn(false);
        $backend = new MongoSchemaBackend(new MongoMigrationPlanner(), $service->reveal(), $this->prophesize(StorageLayoutService::class)->reveal());

        $this->assertTrue($backend->hasStoredValues($this->schema(), 'meta'));
        $this->assertFalse($backend->hasStoredValues($this->schema(), null));
    }
}
