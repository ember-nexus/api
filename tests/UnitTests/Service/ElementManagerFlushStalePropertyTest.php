<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\Neo4jClientHelper;
use App\Service\AccessResultCacheService;
use App\Service\ElementDefragmentizeService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Service\GraphStructureService;
use App\Service\Mphf\ElementTypeOverlayService;
use App\Service\PendingSearchDocumentService;
use App\Type\FragmentGroup;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Uuid;
use Beste\Psr\Log\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\EventDispatcher\EventDispatcherInterface;
use Syndesi\CypherDataStructures\Type\Node as CypherNode;
use Syndesi\CypherDataStructures\Type\Relation as CypherRelation;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticDataStructures\Type\Document as ElasticDocument;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoDataStructures\Type\Document as MongoDocument;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * A property lives in exactly one store: short scalars in Neo4j, long strings, arrays and objects in MongoDB (with a
 * `true` placeholder in Neo4j). Neo4j merges with `SET += properties` and MongoDB with `$set`, neither of which removes
 * a key, so when an updated (merged) element moves a property from one store to the other, the value it left behind
 * has to be cleared explicitly. Otherwise a stale short value in Neo4j shadows the new long value when reading, and a
 * stale long value stays in MongoDB.
 */
#[Small]
#[CoversClass(ElementManager::class)]
class ElementManagerFlushStalePropertyTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ObjectProphecy<MongoEntityManager>
     */
    private ObjectProphecy $mongoEntityManager;
    /**
     * @var ObjectProphecy<CypherEntityManager>
     */
    private ObjectProphecy $cypherEntityManager;
    /**
     * @var ObjectProphecy<ElasticEntityManager>
     */
    private ObjectProphecy $elasticEntityManager;
    /**
     * @var ObjectProphecy<ElementFragmentizeService>
     */
    private ObjectProphecy $elementFragmentizeService;
    private ElementManager $elementManager;

    protected function setUp(): void
    {
        $this->mongoEntityManager = $this->prophesize(MongoEntityManager::class);
        $this->elasticEntityManager = $this->prophesize(ElasticEntityManager::class);
        $this->cypherEntityManager = $this->prophesize(CypherEntityManager::class);
        $cypherEntityManager = $this->cypherEntityManager;
        $this->elementFragmentizeService = $this->prophesize(ElementFragmentizeService::class);
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolve(Argument::any())->willReturn(null);
        $elementTypeService->forget(Argument::any())->will(static fn () => null);
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $eventDispatcher->dispatch(Argument::any())->willReturnArgument(0);

        $cypherEntityManager->merge(Argument::cetera())->willReturn($cypherEntityManager->reveal());
        $cypherEntityManager->flush()->willReturn($cypherEntityManager->reveal());
        $this->mongoEntityManager->merge(Argument::cetera())->willReturn($this->mongoEntityManager->reveal());
        $this->mongoEntityManager->flush()->willReturn($this->mongoEntityManager->reveal());
        $this->elasticEntityManager->merge(Argument::cetera())->willReturn($this->elasticEntityManager->reveal());
        $this->elasticEntityManager->getOneByIdentifier(Argument::cetera())->willReturn(new ElasticDocument());
        $this->elasticEntityManager->flush()->willReturn($this->elasticEntityManager->reveal());

        $this->elementManager = new ElementManager(
            $cypherEntityManager->reveal(),
            $this->mongoEntityManager->reveal(),
            $this->elasticEntityManager->reveal(),
            $this->elementFragmentizeService->reveal(),
            $this->prophesize(ElementDefragmentizeService::class)->reveal(),
            $this->prophesize(Neo4jClientHelper::class)->reveal(),
            $eventDispatcher->reveal(),
            TestLogger::create(),
            $elementTypeService->reveal(),
            $this->prophesize(ElementTypeOverlayService::class)->reveal(),
            $this->prophesize(GraphStructureService::class)->reveal(),
            new PendingSearchDocumentService(),
            new AccessResultCacheService(),
            $this->prophesize(Client404NotFoundExceptionFactory::class)->reveal(),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        );
    }

    /**
     * @param array<string, mixed>      $cypherProperties    what the fragmentizing listeners wrote for Neo4j
     * @param array<string, mixed>      $mongoProperties     what the fragmentizing listeners wrote for MongoDB
     * @param array<string, mixed>|null $storedMongoDocument what MongoDB currently holds, null if there is no document
     */
    private function mergeNode(array $cypherProperties, array $mongoProperties, ?array $storedMongoDocument): FragmentGroup
    {
        $element = (new NodeElement())->setId(Uuid::generate())->setLabel('Data');
        $id = $element->getId()->toString();
        $fragmentGroup = new FragmentGroup(
            (new CypherNode())->addLabel('Data')->addProperties($cypherProperties),
            (new MongoDocument())->setCollection('Data')->setIdentifier($id)->addProperties($mongoProperties),
            (new ElasticDocument())->setIndex('node_data')->setIdentifier($id),
        );
        $this->stubFragmentizeAndStoredDocument($element, $fragmentGroup, 'Data', $storedMongoDocument);

        $this->elementManager->merge($element);
        $this->elementManager->flush();

        return $fragmentGroup;
    }

    /**
     * @param array<string, mixed>|null $storedMongoDocument
     */
    private function stubFragmentizeAndStoredDocument(NodeElementInterface|RelationElementInterface $element, FragmentGroup $fragmentGroup, string $collection, ?array $storedMongoDocument): void
    {
        $this->elementFragmentizeService->fragmentize($element)->willReturn($fragmentGroup);
        $this->mongoEntityManager->getOneByIdentifier($collection, $element->getId()->toString())->willReturn(
            null === $storedMongoDocument
                ? null
                : (new MongoDocument())->setCollection($collection)->setIdentifier($element->getId()->toString())->addProperties($storedMongoDocument)
        );
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function withoutId(array $properties): array
    {
        unset($properties['_id']);

        return $properties;
    }

    public function testShortStringBecomingLongClearsTheOldValueInNeo4j(): void
    {
        $longValue = str_repeat('a', 2000);

        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['name' => 'unchanged'],
            mongoProperties: ['text' => $longValue],
            storedMongoDocument: [],
        );

        $cypherFragment = $fragmentGroup->getCypherFragment();
        $this->assertArrayHasKey('text', $cypherFragment->getProperties());
        $this->assertNull($cypherFragment->getProperty('text'));
        $this->assertSame('unchanged', $cypherFragment->getProperty('name'));
        $this->assertSame($longValue, $fragmentGroup->getMongoFragment()->getProperty('text'));
    }

    public function testLongStringBecomingShortClearsTheOldValueInMongo(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['text' => 'now short'],
            mongoProperties: [],
            storedMongoDocument: ['text' => str_repeat('a', 2000)],
        );

        $mongoFragment = $fragmentGroup->getMongoFragment();
        $this->assertArrayHasKey('text', $mongoFragment->getProperties());
        $this->assertNull($mongoFragment->getProperty('text'));
        $this->assertSame('now short', $fragmentGroup->getCypherFragment()->getProperty('text'));
    }

    public function testArrayBecomingScalarClearsTheOldValueInMongo(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['list' => 5],
            mongoProperties: [],
            storedMongoDocument: ['list' => ['a', 'b']],
        );

        $this->assertArrayHasKey('list', $fragmentGroup->getMongoFragment()->getProperties());
        $this->assertNull($fragmentGroup->getMongoFragment()->getProperty('list'));
    }

    public function testScalarBecomingArrayClearsTheOldValueInNeo4j(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: [],
            mongoProperties: ['list' => ['a', 'b']],
            storedMongoDocument: [],
        );

        $this->assertArrayHasKey('list', $fragmentGroup->getCypherFragment()->getProperties());
        $this->assertNull($fragmentGroup->getCypherFragment()->getProperty('list'));
    }

    public function testPropertyStayingInMongoKeepsItsNeo4jPlaceholder(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['list' => true],
            mongoProperties: ['list' => ['a', 'b']],
            storedMongoDocument: ['list' => ['c']],
        );

        $this->assertTrue($fragmentGroup->getCypherFragment()->getProperty('list'));
        $this->assertSame(['a', 'b'], $fragmentGroup->getMongoFragment()->getProperty('list'));
    }

    public function testPropertiesWhichWereNeverInMongoDoNotGetANullThere(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['name' => 'short', 'count' => 3],
            mongoProperties: [],
            storedMongoDocument: ['unrelated' => str_repeat('a', 2000)],
        );

        $this->assertSame([], $this->withoutId($fragmentGroup->getMongoFragment()->getProperties()));
    }

    public function testMissingMongoDocumentNeedsNoCleanup(): void
    {
        $fragmentGroup = $this->mergeNode(
            cypherProperties: ['name' => 'short'],
            mongoProperties: [],
            storedMongoDocument: null,
        );

        $this->assertSame([], $this->withoutId($fragmentGroup->getMongoFragment()->getProperties()));
        $this->assertSame(['name' => 'short'], $fragmentGroup->getCypherFragment()->getProperties());
    }

    public function testRelationsAreCleanedUpToo(): void
    {
        $relation = (new RelationElement())->setId(Uuid::generate())->setType('RELATED');
        $id = $relation->getId()->toString();
        $fragmentGroup = new FragmentGroup(
            (new CypherRelation())->setType('RELATED')->addProperties(['short' => 'now short']),
            (new MongoDocument())->setCollection('RELATED')->setIdentifier($id)->addProperties(['long' => str_repeat('a', 2000)]),
            (new ElasticDocument())->setIndex('relation')->setIdentifier($id),
        );
        $this->stubFragmentizeAndStoredDocument($relation, $fragmentGroup, 'RELATED', ['short' => str_repeat('b', 2000)]);

        $this->elementManager->merge($relation);
        $this->elementManager->flush();

        $this->assertArrayHasKey('long', $fragmentGroup->getCypherFragment()->getProperties());
        $this->assertNull($fragmentGroup->getCypherFragment()->getProperty('long'));
        $this->assertArrayHasKey('short', $fragmentGroup->getMongoFragment()->getProperties());
        $this->assertNull($fragmentGroup->getMongoFragment()->getProperty('short'));
    }

    public function testCreateWritesNothingExtra(): void
    {
        $element = (new NodeElement())->setId(Uuid::generate())->setLabel('Data');
        $id = $element->getId()->toString();
        $fragmentGroup = new FragmentGroup(
            (new CypherNode())->addLabel('Data')->addProperties(['name' => 'short']),
            (new MongoDocument())->setCollection('Data')->setIdentifier($id)->addProperties(['text' => str_repeat('a', 2000)]),
            (new ElasticDocument())->setIndex('node_data')->setIdentifier($id),
        );
        $this->elementFragmentizeService->fragmentize($element)->willReturn($fragmentGroup);
        $this->mongoEntityManager->create(Argument::cetera())->willReturn($this->mongoEntityManager->reveal());
        $this->cypherEntityManager->create(Argument::cetera())->willReturn($this->cypherEntityManager->reveal());
        $this->elasticEntityManager->create(Argument::cetera())->willReturn($this->elasticEntityManager->reveal());

        $this->elementManager->create($element);
        $this->elementManager->flush();

        $this->assertSame(['name' => 'short'], $fragmentGroup->getCypherFragment()->getProperties());
        $this->assertSame(['text' => str_repeat('a', 2000)], $this->withoutId($fragmentGroup->getMongoFragment()->getProperties()));
    }
}
