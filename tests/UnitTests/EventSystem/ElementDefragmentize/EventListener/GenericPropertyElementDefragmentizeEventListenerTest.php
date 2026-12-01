<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementDefragmentize\EventListener;

use App\EventSystem\ElementDefragmentize\Event\NodeElementDefragmentizeEvent;
use App\EventSystem\ElementDefragmentize\Event\RelationElementDefragmentizeEvent;
use App\EventSystem\ElementDefragmentize\EventListener\GenericPropertyElementDefragmentizeEventListener;
use App\Service\Placement\Neo4jValueCodec;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\SchemaService;
use App\Type\NodeElement;
use App\Type\RelationElement;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Syndesi\CypherDataStructures\Type\Node;
use Syndesi\CypherDataStructures\Type\Relation;
use Syndesi\MongoDataStructures\Type\Document;

#[Small]
#[CoversClass(GenericPropertyElementDefragmentizeEventListener::class)]
class GenericPropertyElementDefragmentizeEventListenerTest extends TestCase
{
    use \Prophecy\PhpUnit\ProphecyTrait;

    public function testTruePlaceholderIsDroppedWhenMongoHoldsTheValue(): void
    {
        $cypher = new Node();
        $cypher->addProperty('list', true);
        $cypher->addProperty('name', 'abc');
        $mongo = new Document();
        $mongo->addProperty('list', [1, 2]);

        $element = new NodeElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onNodeElementDefragmentizeEvent(new NodeElementDefragmentizeEvent($element, $cypher, $mongo));

        $this->assertSame(['list' => [1, 2], 'name' => 'abc'], $element->getProperties());
    }

    public function testTrueWithoutMongoCounterpartIsKept(): void
    {
        $cypher = new Node();
        $cypher->addProperty('flag', true);

        $element = new NodeElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onNodeElementDefragmentizeEvent(new NodeElementDefragmentizeEvent($element, $cypher, null));

        $this->assertSame(['flag' => true], $element->getProperties());
    }

    public function testFalseIsNotTreatedAsPlaceholder(): void
    {
        $cypher = new Node();
        $cypher->addProperty('list', false);
        $mongo = new Document();
        $mongo->addProperty('list', [1]);

        $element = new NodeElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onNodeElementDefragmentizeEvent(new NodeElementDefragmentizeEvent($element, $cypher, $mongo));

        $this->assertFalse($element->getProperties()['list']);
    }

    public function testBsonValuesAreConvertedToArrays(): void
    {
        $cypher = new Relation();
        $mongo = new Document();
        $mongo->addProperty('list', new BSONArray([1, 2]));
        $mongo->addProperty('map', new BSONDocument(['a' => 'b']));

        $element = new RelationElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onRelationElementDefragmentizeEvent(new RelationElementDefragmentizeEvent($element, $cypher, $mongo));

        $this->assertSame(['list' => [1, 2], 'map' => ['a' => 'b']], $element->getProperties());
    }

    public function testReservedPropertiesAndNullsAreRemoved(): void
    {
        $cypher = new Node();
        $cypher->addProperty('id', 'x');
        $cypher->addProperty('nothing', null);
        $cypher->addProperty('kept', 1);

        $element = new NodeElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onNodeElementDefragmentizeEvent(new NodeElementDefragmentizeEvent($element, $cypher, null));

        $this->assertSame(['kept' => 1], $element->getProperties());
    }

    private function createLayoutService(): StorageLayoutService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(\Prophecy\Argument::any())->willReturn(null);
        $schemaService->getStored(\Prophecy\Argument::any())->willReturn(null);

        return new StorageLayoutService($schemaService->reveal());
    }

    public function testEmptyDocumentsStayObjectsOnEveryLevel(): void
    {
        $cypher = new Node();
        $cypher->addProperty('a', true);
        $cypher->addProperty('b', true);
        $cypher->addProperty('c', true);
        $mongo = new Document();
        $mongo->addProperty('a', new BSONDocument());
        $mongo->addProperty('b', new BSONArray());
        $mongo->addProperty('c', new BSONDocument(['d' => new BSONDocument(), 'e' => new BSONArray([new BSONDocument()])]));

        $element = new NodeElement();
        (new GenericPropertyElementDefragmentizeEventListener($this->createLayoutService(), new Neo4jValueCodec()))
            ->onNodeElementDefragmentizeEvent(new NodeElementDefragmentizeEvent($element, $cypher, $mongo));

        $this->assertSame('{"a":{},"b":[],"c":{"d":{},"e":[{}]}}', json_encode($element->getProperties()));
    }
}
