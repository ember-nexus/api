<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema\Backend;

use App\Service\Schema\Backend\ElasticsearchSchemaBackend;
use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Service\Schema\ElasticsearchMigrationService;
use App\Service\Schema\ServerVersionService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(ElasticsearchSchemaBackend::class)]
class ElasticsearchSchemaBackendTest extends TestCase
{
    use ProphecyTrait;

    private function schema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['year' => ['type' => 'integer']]);
    }

    public function testTargetIsElasticsearch(): void
    {
        $backend = new ElasticsearchSchemaBackend(new ElasticsearchMigrationPlanner(), $this->prophesize(ElasticsearchMigrationService::class)->reveal(), $this->prophesize(ServerVersionService::class)->reveal());

        $this->assertSame('elasticsearch', $backend->getTarget());
        $this->assertFalse($backend->hasStoredValues($this->schema(), null), 'the search is secondary, it never holds values back');
    }

    public function testPlanComparesTheSchemaWithTheStateOfTheIndex(): void
    {
        $service = $this->prophesize(ElasticsearchMigrationService::class);
        $service->getElasticsearchProperties('node_book')->willReturn(null);
        $service->getElasticsearchDynamicTemplates('node_book')->willReturn([]);
        $versions = $this->prophesize(ServerVersionService::class);
        $versions->getElasticsearchVersion()->willReturn('8.15.0');
        $backend = new ElasticsearchSchemaBackend(new ElasticsearchMigrationPlanner(), $service->reveal(), $versions->reveal());

        $steps = $backend->plan($this->schema());

        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX], array_column($steps, 'action'));
        $this->assertSame('elasticsearch', $steps[0]['target']);
    }

    public function testPlanIsEmptyIfTheIndexIsUpToDate(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $service = $this->prophesize(ElasticsearchMigrationService::class);
        $service->getElasticsearchProperties('node_book')->willReturn($planner->buildMapping($this->schema()));
        $service->getElasticsearchDynamicTemplates('node_book')->willReturn([]);
        $versions = $this->prophesize(ServerVersionService::class);
        $versions->getElasticsearchVersion()->willReturn(null);

        $this->assertSame([], (new ElasticsearchSchemaBackend($planner, $service->reveal(), $versions->reveal()))->plan($this->schema()));
    }

    public function testExecuteIsDelegatedToTheService(): void
    {
        $step = ['target' => 'elasticsearch', 'statement' => '{}'];
        $service = $this->prophesize(ElasticsearchMigrationService::class);
        $service->execute($step)->shouldBeCalledOnce();

        (new ElasticsearchSchemaBackend(new ElasticsearchMigrationPlanner(), $service->reveal(), $this->prophesize(ServerVersionService::class)->reveal()))->execute($step);
    }
}
