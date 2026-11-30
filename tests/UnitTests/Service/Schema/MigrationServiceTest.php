<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Contract\ElementInterface;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementManager;
use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Service\Schema\MigrationService;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\SchemaMigrationPlanner;
use App\Service\Schema\SchemaService;
use App\Service\Schema\SecondaryDatabaseMigrationService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\MigrationStatus;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Uuid;
use Exception;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

#[Small]
#[CoversClass(MigrationService::class)]
class MigrationServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string SCHEMA_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

    /** @var array<string, ElementInterface> */
    private array $elements = [];

    /** @var list<string> */
    private array $executedStatements = [];

    /** @var list<array{name: string, labelsOrTypes: list<string>}> */
    private array $existingIndices = [];

    private ?string $failingStatement = null;

    /** @var array<string, string> */
    private array $locks = [];

    private SchemaDefinition $schema;

    protected function setUp(): void
    {
        $this->elements = [];
        $this->executedStatements = [];
        $this->existingIndices = [];
        $this->failingStatement = null;
        $this->locks = [];
        $this->schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['title' => ['type' => 'keyword'], 'year' => ['type' => 'integer']]);
    }

    private function createService(): MigrationService
    {
        $test = $this;
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::any())->will(function (array $args) use ($test): SummarizedResult {
            $text = $args[0]->getText();
            $reference = null;
            if (str_starts_with($text, 'SHOW INDEXES')) {
                return new SummarizedResult($reference, array_map(
                    static fn (array $index): CypherMap => new CypherMap($index),
                    $test->existingIndices
                ));
            }
            if (str_contains($text, 'MATCH (m:Migration {status: $status})')) {
                $ids = [];
                foreach ($test->elements as $id => $element) {
                    if ($element instanceof NodeElement && 'Migration' === $element->getLabel() && ($element->getProperty('status') === $args[0]->getParameters()['status'])) {
                        $ids[] = new CypherMap(['id' => $id]);
                    }
                }

                return new SummarizedResult($reference, $ids);
            }
            if (null !== $test->failingStatement && str_contains($text, $test->failingStatement)) {
                throw new Exception('index creation failed');
            }
            $test->executedStatements[] = $text;

            return new SummarizedResult($reference, []);
        });
        $cypher = $this->prophesize(CypherEntityManager::class);
        $cypher->getClient()->willReturn($client->reveal());

        $elementManager = $this->prophesize(ElementManager::class);
        $elementManager->create(Argument::any())->will(function (array $args) use ($test, $elementManager) {
            $test->elements[$args[0]->getId()->toString()] = $args[0];

            return $elementManager->reveal();
        });
        $elementManager->merge(Argument::any())->will(function (array $args) use ($elementManager) {
            return $elementManager->reveal();
        });
        $elementManager->flush()->willReturn($elementManager->reveal());
        $elementManager->getElement(Argument::any())->will(fn (array $args) => $test->elements[$args[0]->toString()] ?? null);

        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getStoredOrFail('Book')->will(fn () => $test->schema);
        $schemaService->getIdOrFail('Book')->willReturn(Uuid::fromString(self::SCHEMA_ID));

        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::type('string'), Argument::type('string'), 'PX', Argument::type('int'), 'NX')->will(function (array $args) use ($test) {
            if (isset($test->locks[$args[0]])) {
                return null;
            }
            $test->locks[$args[0]] = $args[1];

            return 'OK';
        });
        $redis->get(Argument::type('string'))->will(fn (array $args) => $test->locks[$args[0]] ?? null);
        $redis->del(Argument::any())->will(function (array $args) use ($test) {
            foreach ($args[0] as $key) {
                unset($test->locks[$key]);
            }

            return 1;
        });

        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        // the schema of the tests is already applied to Elasticsearch and MongoDB, only Neo4j needs steps
        $elasticsearchPlanner = new ElasticsearchMigrationPlanner();
        $mongoPlanner = new MongoMigrationPlanner();
        $secondary = $this->prophesize(SecondaryDatabaseMigrationService::class);
        $secondary->getElasticsearchProperties(Argument::type('string'))->will(fn () => $test->schema instanceof SchemaDefinition ? $elasticsearchPlanner->buildMapping($test->schema) : []);
        $secondary->getMongoCollection(Argument::type('string'))->will(fn () => ['validator' => $test->schema instanceof SchemaDefinition ? $mongoPlanner->buildValidator($test->schema) : null]);

        return new MigrationService(
            $cypher->reveal(),
            $elementManager->reveal(),
            $schemaService->reveal(),
            new SchemaMigrationPlanner(),
            $elasticsearchPlanner,
            $mongoPlanner,
            $secondary->reveal(),
            $redis->reveal(),
            new RedisKeyFactory(),
            new NullLogger(),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal())
        );
    }

    private function generate(MigrationService $service): Uuid
    {
        $id = $service->generate('Book');
        $this->assertNotNull($id);

        return $id;
    }

    private function statusOf(Uuid $id): string
    {
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];

        return $node->getProperty('status');
    }

    public function testGenerateCreatesAPendingMigrationConnectedToTheSchema(): void
    {
        $id = $this->generate($this->createService());

        /** @var NodeElement $migration */
        $migration = $this->elements[$id->toString()];
        $this->assertSame('Migration', $migration->getLabel());
        $this->assertSame('pending', $migration->getProperty('status'));
        $this->assertSame('Book', $migration->getProperty('schemaName'));
        $this->assertSame(2, $migration->getProperty('stepCount'));
        $this->assertCount(2, $migration->getProperty('_steps'));
        $relations = array_values(array_filter($this->elements, static fn (ElementInterface $element): bool => $element instanceof RelationElement));
        $this->assertCount(1, $relations);
        $this->assertSame('HAS_MIGRATIONS', $relations[0]->getType());
        $this->assertSame(self::SCHEMA_ID, $relations[0]->getStart()->toString());
        $this->assertSame($id->toString(), $relations[0]->getEnd()->toString());
        $this->assertSame([], $this->executedStatements, 'generating does not touch the database');
    }

    public function testGenerateReturnsNullIfThereIsNothingToDo(): void
    {
        $this->existingIndices = [
            ['name' => 'ember_schema_Book_title', 'labelsOrTypes' => ['Book']],
            ['name' => 'ember_schema_Book_year', 'labelsOrTypes' => ['Book']],
        ];

        $this->assertNull($this->createService()->generate('Book'));
        $this->assertSame([], $this->elements);
    }

    public function testRunningRequiresTheMigrationToBeQueued(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);

        try {
            $service->run($id);
            $this->fail('Expected a conflict.');
        } catch (Client409ConflictException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], $this->executedStatements);
        $this->assertSame(MigrationStatus::SUCCEEDED, $service->run($id, true));
    }

    public function testQueuedMigrationsAreRunStepByStep(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->assertSame('queued', $this->statusOf($id));

        $this->assertSame(MigrationStatus::SUCCEEDED, $service->run($id));

        $this->assertCount(2, $this->executedStatements);
        $this->assertSame('succeeded', $this->statusOf($id));
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $this->assertNull($node->getProperty('error'));
        $this->assertSame(['succeeded', 'succeeded'], array_map(static fn (array $step): string => $step['status'], $node->getProperty('_steps')));
        $this->assertSame([], $this->locks, 'the lock is released');
    }

    public function testFailingStepsAreRecordedAndStopTheMigration(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->failingStatement = 'ember_schema_Book_title';

        $this->assertSame(MigrationStatus::FAILED, $service->run($id));

        $this->assertSame('failed', $this->statusOf($id));
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $this->assertStringContainsString('index creation failed', $node->getProperty('error'));
        $this->assertSame(['failed', 'pending'], array_map(static fn (array $step): string => $step['status'], $node->getProperty('_steps')));
        $this->assertSame([], $this->locks);

        $this->failingStatement = null;
        $service->queue($id);
        $this->assertSame(MigrationStatus::SUCCEEDED, $service->run($id));
        $this->assertNull($node->getProperty('error'));
    }

    public function testRunningIsRefusedWhileSomebodyElseRunsTheMigration(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->locks['lock:migration:'.$id->toString()] = 'other';

        $this->expectException(Client409ConflictException::class);
        $service->run($id);
    }

    public function testQueueAndCancelFollowTheLifeCycle(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);

        $service->cancel($id);
        $this->assertSame('cancelled', $this->statusOf($id));
        foreach ([fn () => $service->queue($id), fn () => $service->cancel($id)] as $action) {
            try {
                $action();
                $this->fail('Expected a conflict.');
            } catch (Client409ConflictException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQueuedMigrationsAreRunByRunQueued(): void
    {
        $service = $this->createService();
        $first = $this->generate($service);
        $service->queue($first);
        $cancelled = $this->generate($service);
        $service->cancel($cancelled);
        $progress = [];

        $result = $service->runQueued(static function (Uuid $id, MigrationStatus $status) use (&$progress): void {
            $progress[$id->toString()] = $status->value;
        });

        $this->assertSame(['succeeded' => 1, 'failed' => 0, 'interrupted' => 0], $result);
        $this->assertSame([$first->toString() => 'succeeded'], $progress);
        $this->assertSame('cancelled', $this->statusOf($cancelled));
    }

    public function testInterruptedMigrationsAreMarkedAsFailed(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $node->addProperty('status', 'running');

        $result = $service->runQueued();

        $this->assertSame(1, $result['interrupted']);
        $this->assertSame('failed', $this->statusOf($id));
        $this->assertSame('The migration was interrupted.', $node->getProperty('error'));
    }

    public function testMigrationsWhichAreStillLockedAreNotInterrupted(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $node->addProperty('status', 'running');
        $this->locks['lock:migration:'.$id->toString()] = 'other';

        $this->assertSame(0, $service->runQueued()['interrupted']);
        $this->assertSame('running', $this->statusOf($id));
    }

    public function testUnknownMigrationsAreNotFound(): void
    {
        $service = $this->createService();
        $this->expectException(Client404NotFoundException::class);
        $service->queue(Uuid::generate());
    }

    public function testPlanListsTheStepsWithoutChangingAnything(): void
    {
        $steps = $this->createService()->plan('Book');

        $this->assertCount(2, $steps);
        $this->assertSame([], $this->elements);
        $this->assertSame([], $this->executedStatements);
    }

    public function testElementsWhichAreNoMigrationsAreNotFound(): void
    {
        $service = $this->createService();
        $other = (new NodeElement())->setLabel('Data')->setId(Uuid::generate());
        $this->elements[$other->getId()->toString()] = $other;

        $this->expectException(Client404NotFoundException::class);
        $service->assertMigrationExists($other->getId());
    }
}
