<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementFragmentize\EventListener;

use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\Event\RelationElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\EventListener\GenericPropertyElementFragmentizeEventListener;
use App\Exception\Server500LogicErrorException;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\Placement\Neo4jValueCodec;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\SchemaDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use stdClass;
use Syndesi\CypherDataStructures\Type\Node;
use Syndesi\CypherDataStructures\Type\Relation;
use Syndesi\ElasticDataStructures\Type\Document as ElasticDocument;
use Syndesi\MongoDataStructures\Type\Document as MongoDocument;

#[Small]
#[CoversClass(GenericPropertyElementFragmentizeEventListener::class)]
class GenericPropertyElementFragmentizeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param array<string, mixed> $properties
     */
    private function fragmentizeNode(array $properties): NodeElementFragmentizeEvent
    {
        $element = new NodeElement();
        $element->addProperties($properties);
        $event = new NodeElementFragmentizeEvent($element, new Node(), new MongoDocument(), new ElasticDocument());
        (new GenericPropertyElementFragmentizeEventListener(
            $this->createLayoutService(),
            new Neo4jValueCodec(),
            $this->prophesize(Server500InternalServerErrorExceptionFactory::class)->reveal(),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        ))->onNodeElementFragmentizeEvent($event);

        return $event;
    }

    public function testArrayPropertyGetsTruePlaceholderInNeo4jAndValueInMongo(): void
    {
        $event = $this->fragmentizeNode(['list' => [1, 2], 'map' => ['a' => 'b']]);

        $this->assertTrue($event->getCypherFragment()->getProperties()['list']);
        $this->assertTrue($event->getCypherFragment()->getProperties()['map']);
        $this->assertSame([1, 2], $event->getMongoFragment()->getProperties()['list']);
        $this->assertSame(['a' => 'b'], $event->getMongoFragment()->getProperties()['map']);
    }

    public function testObjectPropertyGetsTruePlaceholderInNeo4jAndValueInMongo(): void
    {
        $object = new stdClass();
        $event = $this->fragmentizeNode(['object' => $object]);

        $this->assertTrue($event->getCypherFragment()->getProperties()['object']);
        $this->assertSame($object, $event->getMongoFragment()->getProperties()['object']);
    }

    public function testScalarPropertiesStayInNeo4jOnly(): void
    {
        $event = $this->fragmentizeNode(['int' => 5, 'flag' => false, 'text' => 'abc']);

        $this->assertSame(['int' => 5, 'flag' => false, 'text' => 'abc'], $event->getCypherFragment()->getProperties());
        $this->assertSame([], $event->getMongoFragment()->getProperties());
    }

    public function testLongStringIsMovedToMongo(): void
    {
        $long = str_repeat('a', 1025);
        $event = $this->fragmentizeNode(['text' => $long]);

        $this->assertArrayNotHasKey('text', $event->getCypherFragment()->getProperties());
        $this->assertSame($long, $event->getMongoFragment()->getProperties()['text']);
    }

    public function testRelationEventAlsoUsesPlaceholder(): void
    {
        $element = new RelationElement();
        $element->addProperties(['list' => [1]]);
        $event = new RelationElementFragmentizeEvent($element, new Relation(), new MongoDocument(), new ElasticDocument());
        (new GenericPropertyElementFragmentizeEventListener(
            $this->createLayoutService(),
            new Neo4jValueCodec(),
            $this->prophesize(Server500InternalServerErrorExceptionFactory::class)->reveal(),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        ))->onRelationElementFragmentizeEvent($event);

        $this->assertTrue($event->getCypherFragment()->getProperties()['list']);
        $this->assertSame([1], $event->getMongoFragment()->getProperties()['list']);
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param array<string, mixed>|null           $placement
     */
    private function fragmentizeNodeWithSchema(array $properties, array $definitions, ?array $placement = null, ?Server500LogicErrorExceptionFactory $factory = null): NodeElementFragmentizeEvent
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective('Place')->willReturn(new SchemaDefinition(ElementKind::NODE, 'Place', properties: $definitions, placement: $placement));
        $schemaService->getStored(\Prophecy\Argument::any())->willReturn(null);
        $element = (new NodeElement())->setLabel('Place');
        $element->addProperties($properties);
        $event = new NodeElementFragmentizeEvent($element, new Node(), new MongoDocument(), new ElasticDocument());
        (new GenericPropertyElementFragmentizeEventListener(
            new StorageLayoutService($schemaService->reveal()),
            new Neo4jValueCodec(),
            $this->prophesize(Server500InternalServerErrorExceptionFactory::class)->reveal(),
            $factory ?? $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        ))->onNodeElementFragmentizeEvent($event);

        return $event;
    }

    public function testConfiguredNeo4jPlacementWhichCanNotStoreTheValueFailsLoudly(): void
    {
        $exception = new Server500LogicErrorException('type', 'title', 500, 'detail');
        $factory = $this->prophesize(Server500LogicErrorExceptionFactory::class);
        $factory->createFromTemplate(\Prophecy\Argument::containingString("'data'"), \Prophecy\Argument::any())->shouldBeCalledOnce()->willReturn($exception);

        $this->expectExceptionObject($exception);

        $this->fragmentizeNodeWithSchema(['data' => ['a' => 1]], ['data' => ['type' => 'object', 'storage' => 'graph']], factory: $factory->reveal());
    }

    public function testConfiguredRoleWhichCanNotStoreTheValueFailsLoudly(): void
    {
        $exception = new Server500LogicErrorException('type', 'title', 500, 'detail');
        $factory = $this->prophesize(Server500LogicErrorExceptionFactory::class);
        $factory->createFromTemplate(\Prophecy\Argument::any(), \Prophecy\Argument::any())->shouldBeCalledOnce()->willReturn($exception);

        $this->expectExceptionObject($exception);

        $this->fragmentizeNodeWithSchema(['data' => [1, 2]], ['data' => ['type' => 'list']], ['roles' => ['structured' => 'graph']], $factory->reveal());
    }

    public function testConfiguredPointInNeo4jIsStoredNatively(): void
    {
        $event = $this->fragmentizeNodeWithSchema(
            ['where' => ['type' => 'Point', 'coordinates' => [13.4, 52.5]]],
            ['where' => ['type' => 'point', 'storage' => 'graph']],
        );

        $this->assertInstanceOf(\Laudis\Neo4j\Types\WGS84Point::class, $event->getCypherFragment()->getProperties()['where']);
        $this->assertSame([], $event->getMongoFragment()->getProperties());
    }

    public function testLongStringWithoutConfigurationStillFallsBackSilently(): void
    {
        $long = str_repeat('a', 2000);
        $event = $this->fragmentizeNodeWithSchema(['text' => $long], ['text' => ['type' => 'string']]);

        $this->assertArrayNotHasKey('text', $event->getCypherFragment()->getProperties());
        $this->assertSame($long, $event->getMongoFragment()->getProperties()['text']);
    }

    public function testConfiguredStringInNeo4jStaysThereWhenLong(): void
    {
        $long = str_repeat('a', 2000);
        $event = $this->fragmentizeNodeWithSchema(['text' => $long], ['text' => ['type' => 'string', 'storage' => 'graph']]);

        $this->assertSame($long, $event->getCypherFragment()->getProperties()['text']);
    }

    private function createLayoutService(): StorageLayoutService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(\Prophecy\Argument::any())->willReturn(null);
        $schemaService->getStored(\Prophecy\Argument::any())->willReturn(null);

        return new StorageLayoutService($schemaService->reveal());
    }
}
