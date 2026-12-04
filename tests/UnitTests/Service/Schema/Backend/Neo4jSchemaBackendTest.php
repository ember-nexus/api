<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema\Backend;

use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\Backend\Neo4jSchemaBackend;
use App\Service\Schema\Neo4jMigrationPlanner;
use App\Service\Schema\ServerVersionService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\StorageLayout;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use RuntimeException;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

#[Small]
#[CoversClass(Neo4jSchemaBackend::class)]
class Neo4jSchemaBackendTest extends TestCase
{
    use ProphecyTrait;

    public function testTargetIsNeo4j(): void
    {
        $backend = new Neo4jSchemaBackend($this->createStub(CypherEntityManager::class), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class));

        $this->assertSame('neo4j', $backend->getTarget());
    }

    public function testUnsupportedIndexStepsFailWithTheirDescription(): void
    {
        $backend = new Neo4jSchemaBackend($this->createStub(CypherEntityManager::class), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Neo4j 5.0 does not provide');
        $backend->execute(['action' => Neo4jMigrationPlanner::ACTION_UNSUPPORTED_INDEX, 'description' => 'Neo4j 5.0 does not provide an index.', 'statement' => '']);
    }

    public function testPlanReadsTheIndicesWithTheirState(): void
    {
        $planner = new Neo4jMigrationPlanner();
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['a' => ['type' => 'string', 'index' => 'exact']]);
        $name = $planner->getIndexName($schema, 'a', SchemaIndexIntent::EXACT);
        $summary = null;
        $statement = null;
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::type(Statement::class))->will(function (array $args) use (&$statement, &$summary, $name) {
            $statement = $args[0];

            return new SummarizedResult($summary, [new CypherMap(['name' => $name, 'labelsOrTypes' => ['Book'], 'type' => 'RANGE', 'properties' => ['a'], 'state' => 'FAILED'])]);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());
        $versions = $this->prophesize(ServerVersionService::class);
        $versions->getNeo4jVersion()->willReturn('5.26.0');
        $layouts = $this->prophesize(StorageLayoutService::class);
        $layouts->getLayout('Book')->willReturn(new StorageLayout($schema->getProperties()));

        $steps = (new Neo4jSchemaBackend($cypher->reveal(), $planner, $versions->reveal(), $layouts->reveal()))->plan($schema);

        $this->assertStringContainsString('state', $statement->getText());
        $this->assertSame(['ens_', 'Book'], [$statement->getParameters()['prefix'], $statement->getParameters()['type']]);
        $this->assertSame([Neo4jMigrationPlanner::ACTION_DROP_INDEX, Neo4jMigrationPlanner::ACTION_CREATE_INDEX], array_column($steps, 'action'), 'failed indices are built again');
    }

    public function testStatementsAreRun(): void
    {
        $summary = null;
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Statement::create('DROP INDEX x IF EXISTS'))->willReturn(new SummarizedResult($summary, []))->shouldBeCalledOnce();
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());

        (new Neo4jSchemaBackend($cypher->reveal(), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class)))
            ->execute(['action' => Neo4jMigrationPlanner::ACTION_DROP_INDEX, 'statement' => 'DROP INDEX x IF EXISTS']);
    }

    public function testCreatedIndicesAreAwaitedUntilTheyAreOnline(): void
    {
        $summary = null;
        $statements = [];
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::type(Statement::class))->will(function (array $args) use (&$statements, &$summary) {
            $statements[] = [$args[0]->getText(), $args[0]->getParameters()];

            return new SummarizedResult($summary, []);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());

        (new Neo4jSchemaBackend($cypher->reveal(), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class)))
            ->execute(['action' => Neo4jMigrationPlanner::ACTION_CREATE_INDEX, 'name' => 'ens_x', 'statement' => 'CREATE RANGE INDEX ens_x IF NOT EXISTS FOR (n:Book) ON (n.a)']);

        $this->assertSame([
            ['CREATE RANGE INDEX ens_x IF NOT EXISTS FOR (n:Book) ON (n.a)', []],
            ['CALL db.awaitIndex($name, $seconds)', ['name' => 'ens_x', 'seconds' => Neo4jSchemaBackend::AWAIT_INDEX_TIMEOUT_IN_SECONDS]],
        ], $statements);
    }

    public function testIndicesWhichDoNotComeOnlineFailTheStep(): void
    {
        $summary = null;
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::type(Statement::class))->will(function (array $args) use (&$summary) {
            if (str_starts_with($args[0]->getText(), 'CALL db.awaitIndex')) {
                throw new RuntimeException('Index population failed.');
            }
            if (str_starts_with($args[0]->getText(), 'SHOW INDEXES')) {
                return new SummarizedResult($summary, [new CypherMap(['state' => 'FAILED', 'populationPercent' => 12.0])]);
            }

            return new SummarizedResult($summary, []);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The index 'ens_x' is not online (state FAILED): Index population failed.");
        (new Neo4jSchemaBackend($cypher->reveal(), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class)))
            ->execute(['action' => Neo4jMigrationPlanner::ACTION_CREATE_INDEX, 'name' => 'ens_x', 'statement' => 'CREATE RANGE INDEX ens_x IF NOT EXISTS FOR (n:Book) ON (n.a)']);
    }

    public function testStoredValuesAreLookedUpWithOneRow(): void
    {
        $summary = null;
        $statements = [];
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::type(Statement::class))->will(function (array $args) use (&$statements, &$summary) {
            $statements[] = $args[0]->getText();

            return new SummarizedResult($summary, str_contains($args[0]->getText(), 'title') ? [new CypherMap(['found' => 1])] : []);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());
        $backend = new Neo4jSchemaBackend($cypher->reveal(), new Neo4jMigrationPlanner(), $this->createStub(ServerVersionService::class), $this->createStub(StorageLayoutService::class));

        $this->assertTrue($backend->hasStoredValues(new SchemaDefinition(ElementKind::NODE, 'Book'), 'title'));
        $this->assertFalse($backend->hasStoredValues(new SchemaDefinition(ElementKind::RELATION, 'HAS_TAG'), null));
        $this->assertSame([
            'MATCH (e:`Book`) WHERE e.`title` IS NOT NULL RETURN 1 AS found LIMIT 1',
            'MATCH ()-[e:`HAS_TAG`]->() RETURN 1 AS found LIMIT 1',
        ], $statements);
    }
}
