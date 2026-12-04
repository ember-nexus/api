<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\MongoMigrationService;
use ArrayIterator;
use MongoDB\Client as MongoClient;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Model\CollectionInfo;
use MongoDB\Model\IndexInfo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use RuntimeException;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

#[Small]
#[CoversClass(MongoMigrationService::class)]
class MongoMigrationServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<Database> */
    private ObjectProphecy $database;

    /** @var ObjectProphecy<Collection> */
    private ObjectProphecy $collection;

    protected function setUp(): void
    {
        $this->database = $this->prophesize(Database::class);
        $this->collection = $this->prophesize(Collection::class);
        $this->database->selectCollection('Book')->willReturn($this->collection->reveal());
    }

    private function createService(): MongoMigrationService
    {
        $client = $this->prophesize(MongoClient::class);
        $client->selectDatabase('ember')->willReturn($this->database->reveal());
        $entityManager = $this->prophesize(MongoEntityManager::class);
        $entityManager->getClient()->willReturn($client->reveal());
        $entityManager->getDatabase()->willReturn('ember');

        return new MongoMigrationService($entityManager->reveal());
    }

    /**
     * @param list<array<string, mixed>> $indices
     */
    private function givenCollection(?array $validator, array $indices): void
    {
        $options = null === $validator ? [] : ['validator' => $validator];
        $this->database->listCollections(['filter' => ['name' => 'Book']])->willReturn(new ArrayIterator([new CollectionInfo(['name' => 'Book', 'type' => 'collection', 'options' => $options])]));
        $this->collection->listIndexes()->willReturn(new ArrayIterator(array_map(static fn (array $index): IndexInfo => new IndexInfo($index), $indices)));
    }

    public function testMissingCollectionsAreNull(): void
    {
        $this->database->listCollections(['filter' => ['name' => 'Book']])->willReturn(new ArrayIterator([]));

        $this->assertNull($this->createService()->getMongoCollection('Book'));
    }

    public function testCollectionWithoutValidator(): void
    {
        $this->givenCollection(null, [['v' => 2, 'key' => ['_id' => 1], 'name' => '_id_']]);

        $this->assertSame(['validator' => null, 'indexes' => [['name' => '_id_', 'key' => ['_id' => 1]]]], $this->createService()->getMongoCollection('Book'));
    }

    public function testValidatorAndIndicesAreReadAsArrays(): void
    {
        $this->givenCollection(['$jsonSchema' => ['title' => 'ember_nexus_schema']], [['v' => 2, 'key' => ['where' => '2dsphere'], 'name' => 'geo']]);

        $result = $this->createService()->getMongoCollection('Book');

        $this->assertSame(['$jsonSchema' => ['title' => 'ember_nexus_schema']], $result['validator']);
        $this->assertSame([['name' => 'geo', 'key' => ['where' => '2dsphere']]], $result['indexes']);
    }

    public function testTextIndicesReportTheirPropertiesInsteadOfTheInternalKey(): void
    {
        $this->givenCollection(null, [['v' => 2, 'key' => ['_fts' => 'text', '_ftsx' => 1], 'name' => 'text', 'weights' => ['summary' => 1, 'address.city' => 1]]]);

        $result = $this->createService()->getMongoCollection('Book');

        $this->assertSame([['name' => 'text', 'key' => ['address.city' => 'text', 'summary' => 'text']]], $result['indexes'], 'the properties are sorted like the plan sorts them');
    }

    public function testCollectionsAreCreatedWithTheValidator(): void
    {
        $validator = ['$jsonSchema' => ['bsonType' => 'object']];
        $this->database->createCollection('Book', ['validator' => $validator, 'validationLevel' => 'moderate', 'validationAction' => 'error'])->shouldBeCalledOnce();

        $this->createService()->execute($this->step(['operation' => 'create', 'collection' => 'Book', 'validator' => $validator]));
    }

    public function testValidatorsAreUpdatedWithCollMod(): void
    {
        $validator = ['$jsonSchema' => ['bsonType' => 'object']];
        $this->database->command(['collMod' => 'Book', 'validator' => $validator, 'validationLevel' => 'moderate', 'validationAction' => 'error'])->shouldBeCalledOnce();

        $this->createService()->execute($this->step(['operation' => 'update', 'collection' => 'Book', 'validator' => $validator]));
    }

    public function testValidatorsAreRemovedWithAnEmptyValidator(): void
    {
        $this->database->command(['collMod' => 'Book', 'validator' => (object) []])->shouldBeCalledOnce();

        $this->createService()->execute($this->step(['operation' => 'remove', 'collection' => 'Book']));
    }

    public function testIndicesAreCreatedWithTheirName(): void
    {
        $this->collection->createIndex(['where' => '2dsphere'], ['name' => 'ens_book_where_geo_12345678'])->shouldBeCalledOnce();

        $this->createService()->execute($this->step(['operation' => 'create-index', 'collection' => 'Book', 'name' => 'ens_book_where_geo_12345678', 'key' => ['where' => '2dsphere']]));
    }

    public function testIndicesAreDropped(): void
    {
        $this->collection->dropIndex('ens_book_where_geo_12345678')->shouldBeCalledOnce();

        $this->createService()->execute($this->step(['operation' => 'drop-index', 'collection' => 'Book', 'name' => 'ens_book_where_geo_12345678']));
    }

    public function testUnknownOperationsFail(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown MongoDB operation');

        $this->createService()->execute($this->step(['operation' => 'explode', 'collection' => 'Book']));
    }

    public function testInvalidStatementsFail(): void
    {
        $this->expectException(RuntimeException::class);
        $this->database->command(Argument::any())->shouldNotBeCalled();

        $this->createService()->execute(['statement' => '1']);
    }

    public function testStatementsWithoutContentFail(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no statement');

        $this->createService()->execute(['target' => 'mongodb']);
    }

    public function testStatementsWhichWereStoredAsEncodedStringsStillRun(): void
    {
        $this->database->createCollection('Book', Argument::any())->shouldBeCalled();

        $this->createService()->execute(['statement' => json_encode(['operation' => 'create', 'collection' => 'Book', 'validator' => ['$jsonSchema' => ['bsonType' => 'object']]])]);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function step(array $request): array
    {
        return ['target' => 'mongodb', 'statement' => $request];
    }
}
