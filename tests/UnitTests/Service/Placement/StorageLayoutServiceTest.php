<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Placement;

use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\StorageBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

#[Small]
#[CoversClass(StorageLayoutService::class)]
class StorageLayoutServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param array<string, mixed>|null $defaultPlacement
     *
     * @return ObjectProphecy<SchemaService>
     */
    private function createSchemaService(?SchemaDefinition $effective, ?array $defaultPlacement): ObjectProphecy
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn($effective);
        $schemaService->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)->willReturn(
            null === $defaultPlacement ? null : new SchemaDefinition(ElementKind::DEFAULT, BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME, placement: $defaultPlacement)
        );

        return $schemaService;
    }

    /**
     * @param array<string, mixed>|null $placement
     */
    private function createSchema(?array $placement, bool $builtIn = false): SchemaDefinition
    {
        return new SchemaDefinition(
            ElementKind::NODE,
            'Place',
            properties: ['where' => ['type' => 'point'], 'data' => ['type' => 'object']],
            builtIn: $builtIn,
            placement: $placement,
        );
    }

    public function testRolesOfTheDefaultSchemaAreMergedWithTheOwnRoles(): void
    {
        $service = new StorageLayoutService($this->createSchemaService(
            $this->createSchema(['roles' => ['geo' => 'graph']]),
            ['roles' => ['geo' => 'document', 'structured' => 'document']],
        )->reveal());

        $layout = $service->getLayout('Place');

        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('where', null)->storage, 'own role wins');
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('data', null)->storage, 'role of default schema still applies');
    }

    public function testDefaultRolesApplyIfTheTypeHasNoPlacement(): void
    {
        $service = new StorageLayoutService($this->createSchemaService(
            $this->createSchema(null),
            ['roles' => ['geo' => 'graph']],
        )->reveal());

        $placement = $service->getLayout('Place')->getPlacement('where', null);

        $this->assertSame(StorageBackend::NEO4J, $placement->storage);
        $this->assertTrue($placement->configured);
    }

    public function testSearchOfTheTypeWinsOverTheDefaultSchema(): void
    {
        $service = new StorageLayoutService($this->createSchemaService($this->createSchema(['search' => true]), ['search' => false])->reveal());
        $this->assertTrue($service->getLayout('Place')->getPlacement('where', null)->search);

        $service = new StorageLayoutService($this->createSchemaService($this->createSchema(null), ['search' => false])->reveal());
        $this->assertFalse($service->getLayout('Place')->getPlacement('where', null)->search);

        $service = new StorageLayoutService($this->createSchemaService($this->createSchema(null), null)->reveal());
        $this->assertTrue($service->getLayout('Place')->getPlacement('where', null)->search);
    }

    public function testBuiltInSchemasIgnoreAllSettings(): void
    {
        $service = new StorageLayoutService($this->createSchemaService(
            $this->createSchema(['roles' => ['geo' => 'graph'], 'search' => false], builtIn: true),
            ['roles' => ['geo' => 'graph'], 'search' => false],
        )->reveal());

        $layout = $service->getLayout('Place');

        $this->assertNull($layout->getDefinition('where'));
        $this->assertTrue($layout->getPlacement('where', 'x')->search);
    }

    public function testManagedLabelsAreNeverAskedForTheirSchema(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->shouldNotBeCalled();

        $layout = (new StorageLayoutService($schemaService->reveal()))->getLayout(BuiltInSchemaProvider::SCHEMA_LABEL);

        $this->assertNull($layout->getDefinition('anything'));
    }

    public function testTypeWithoutSchemaFollowsTheSearchOfTheDefaultSchema(): void
    {
        $service = new StorageLayoutService($this->createSchemaService(null, ['search' => false, 'roles' => ['geo' => 'graph']])->reveal());

        $layout = $service->getLayout('Brand New');

        $this->assertNull($layout->getDefinition('where'));
        $this->assertFalse($layout->getPlacement('where', 'value')->search);
    }

    public function testTypeWithoutSchemaAndWithoutDefaultPlacementSearchesEverything(): void
    {
        $service = new StorageLayoutService($this->createSchemaService(null, null)->reveal());

        $this->assertTrue($service->getLayout('Brand New')->getPlacement('x', 'value')->search);
    }

    public function testLayoutsOfTypesWithoutSchemaAreNotRemembered(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)->willReturn(null);
        $schemaService->getEffective('Place')->willReturn(null, $this->createSchema(null));
        $service = new StorageLayoutService($schemaService->reveal());

        $this->assertNull($service->getLayout('Place')->getDefinition('where'));
        $this->assertNotNull($service->getLayout('Place')->getDefinition('where'));
        // now cached
        $this->assertNotNull($service->getLayout('Place')->getDefinition('where'));
    }

    public function testResetForgetsLayouts(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getStored(BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME)->willReturn(null);
        $schemaService->getEffective('Place')->shouldBeCalledTimes(2)->willReturn($this->createSchema(null));
        $service = new StorageLayoutService($schemaService->reveal());

        $service->getLayout('Place');
        $service->reset();
        $service->getLayout('Place');
    }
}
