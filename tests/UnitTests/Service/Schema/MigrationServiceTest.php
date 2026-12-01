<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Contract\ElementInterface;
use App\Contract\SchemaBackendInterface;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementManager;
use App\Service\Placement\StorageLayoutService;
use App\Service\QueueService;
use App\Service\Schema\Backend\ElasticsearchSchemaBackend;
use App\Service\Schema\Backend\MongoSchemaBackend;
use App\Service\Schema\Backend\Neo4jSchemaBackend;
use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Service\Schema\ElasticsearchMigrationService;
use App\Service\Schema\MigrationLockService;
use App\Service\Schema\MigrationService;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\MongoMigrationService;
use App\Service\Schema\Neo4jMigrationPlanner;
use App\Service\Schema\SchemaService;
use App\Service\Schema\ServerVersionService;
use App\Service\Schema\TypeWriteLockService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RabbitMQQueueType;
use App\Type\RelationElement;
use App\Type\Schema\MigrationStatus;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\StorageLayout;
use App\Type\Uuid;
use Closure;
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
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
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
    /** @var (Closure(): void)|null runs after every executed statement, e.g. to change the schema between steps */
    private ?Closure $afterStatement = null;

    /** @var array<string, string> */
    private array $locks = [];

    /** @var list<string> */
    private array $refreshedLocks = [];

    /** @var list<array{RabbitMQQueueType, array<string, mixed>}> */
    private array $published = [];
    /** @var list<bool> */
    private array $publishedWhileLocked = [];
    private bool $queueIsDown = false;

    private SchemaDefinition $schema;

    protected function setUp(): void
    {
        $this->elements = [];
        $this->executedStatements = [];
        $this->existingIndices = [];
        $this->failingStatement = null;
        $this->locks = [];
        $this->refreshedLocks = [];
        $this->published = [];
        $this->publishedWhileLocked = [];
        $this->queueIsDown = false;
        $this->schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'index' => 'exact'], 'year' => ['type' => 'integer', 'index' => 'exact']]);
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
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
            if (str_starts_with($text, 'MATCH (s {id: $schemaId})')) {
                $ids = [];
                foreach ($test->elements as $id => $element) {
                    if ($element instanceof NodeElement && 'Migration' === $element->getLabel() && in_array($element->getProperty('status'), $args[0]->getParameters()['statuses'], true)) {
                        $ids[] = new CypherMap(['id' => $id]);
                    }
                }

                return new SummarizedResult($reference, $ids);
            }
            if (str_starts_with($text, 'CALL db.awaitIndex')) {
                // the index of the step before is online right away
                return new SummarizedResult($reference, []);
            }
            if (null !== $test->failingStatement && str_contains($text, $test->failingStatement)) {
                throw new Exception('index creation failed');
            }
            $test->executedStatements[] = $text;
            if (null !== $test->afterStatement) {
                ($test->afterStatement)();
            }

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
        $schemaService->getStoredOrFail('Book', false)->will(fn () => $test->schema);
        $schemaService->getStored('Book')->will(fn () => $test->schema);
        $schemaService->getStored('Gone')->willReturn(null);
        $schemaService->getStoredWithoutCache('Book')->will(fn () => $test->schema);
        $schemaService->getStoredWithoutCache('Gone')->willReturn(null);
        $schemaService->getIdOrFail('Book')->willReturn(Uuid::fromString(self::SCHEMA_ID));

        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::type('string'), Argument::type('string'), 'PX', Argument::type('int'), 'NX')->will(function (array $args) use ($test) {
            if (isset($test->locks[$args[0]])) {
                return null;
            }
            $test->locks[$args[0]] = $args[1];

            return 'OK';
        });
        $redis->eval(Argument::type('string'), 1, Argument::type('string'), Argument::type('string'), Argument::type('string'))->will(function (array $args) use ($test) {
            // the refresh script of the locks: a new TTL if the token still owns the key
            if (($test->locks[$args[2]] ?? null) !== $args[3]) {
                return 0;
            }
            $test->refreshedLocks[] = $args[2];

            return 1;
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
        $queueService = $this->prophesize(QueueService::class);
        $queueService->publishEvent(Argument::cetera())->will(function (array $args) use ($test): void {
            if ($test->queueIsDown) {
                throw new RuntimeException('RabbitMQ is down.');
            }
            // the lock is released before the message is sent, a listener must be able to run the migration right away
            $test->publishedWhileLocked[] = [] !== array_filter(array_keys($test->locks), static fn (string $key): bool => str_starts_with($key, 'lock:migration:'));
            $test->published[] = [$args[0], $args[1]];
        });

        // the schema of the tests is already applied to Elasticsearch and MongoDB, only Neo4j needs steps
        $elasticsearchPlanner = new ElasticsearchMigrationPlanner();
        $mongoPlanner = new MongoMigrationPlanner();
        $elasticsearch = $this->prophesize(ElasticsearchMigrationService::class);
        $elasticsearch->getElasticsearchProperties(Argument::type('string'))->will(fn () => $test->schema instanceof SchemaDefinition ? $elasticsearchPlanner->buildMapping($test->schema) : []);
        $elasticsearch->getElasticsearchDynamicTemplates(Argument::type('string'))->willReturn([]);
        $mongo = $this->prophesize(MongoMigrationService::class);
        $mongo->getMongoCollection(Argument::type('string'))->will(fn () => ['validator' => $test->schema instanceof SchemaDefinition ? $mongoPlanner->buildValidator($test->schema) : null]);
        $layouts = $this->prophesize(StorageLayoutService::class);
        $layouts->getLayout(Argument::type('string'))->will(fn () => new StorageLayout($test->schema->getProperties()));
        $versions = $this->prophesize(ServerVersionService::class);
        $versions->getNeo4jVersion()->willReturn(null);
        $versions->getElasticsearchVersion()->willReturn(null);

        return new MigrationService(
            $cypher->reveal(),
            $elementManager->reveal(),
            $schemaService->reveal(),
            [
                new Neo4jSchemaBackend($cypher->reveal(), new Neo4jMigrationPlanner(), $versions->reveal(), $layouts->reveal()),
                new MongoSchemaBackend($mongoPlanner, $mongo->reveal(), $layouts->reveal()),
                new ElasticsearchSchemaBackend($elasticsearchPlanner, $elasticsearch->reveal(), $versions->reveal()),
            ],
            new MigrationLockService($redis->reveal(), new RedisKeyFactory()),
            new TypeWriteLockService($redis->reveal(), new RedisKeyFactory(), new Client423LockedExceptionFactory($urlGenerator->reveal())),
            $queueService->reveal(),
            new NullLogger(),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal())
        );
    }

    private function indexName(string $property): string
    {
        return (new Neo4jMigrationPlanner())->getIndexName($this->schema, $property, SchemaIndexIntent::EXACT);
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
        $this->assertSame('HAS_MIGRATION', $relations[0]->getType());
        $this->assertSame(self::SCHEMA_ID, $relations[0]->getStart()->toString());
        $this->assertSame($id->toString(), $relations[0]->getEnd()->toString());
        $this->assertSame([], $this->executedStatements, 'generating does not touch the database');
    }

    public function testGenerateReturnsNullIfThereIsNothingToDo(): void
    {
        $this->existingIndices = [
            ['name' => $this->indexName('title'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
            ['name' => $this->indexName('year'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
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
        $this->failingStatement = $this->indexName('title');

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

    public function testMigrationStopsWhenItsSchemaIsChangedBetweenSteps(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        // another request saves the schema while the first step runs
        $this->afterStatement = function (): void {
            $this->schema = $this->schema->withVersion(2);
        };

        $this->assertSame(MigrationStatus::FAILED, $service->run($id));

        $this->assertCount(1, $this->executedStatements, 'the second step is not run');
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $this->assertStringContainsString('schema was changed while the migration was running, step 2', $node->getProperty('error'));
        $this->assertSame(['succeeded', 'pending'], array_map(static fn (array $step): string => $step['status'], $node->getProperty('_steps')));
        $this->assertSame([], $this->locks, 'the lock is released');
    }

    public function testRetriedMigrationsSkipStepsWhichAlreadySucceeded(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->failingStatement = $this->indexName('year');

        $this->assertSame(MigrationStatus::FAILED, $service->run($id));
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $this->assertSame(['succeeded', 'failed'], array_map(static fn (array $step): string => $step['status'], $node->getProperty('_steps')));

        $this->failingStatement = null;
        $this->executedStatements = [];
        $service->queue($id);
        $this->assertSame(MigrationStatus::SUCCEEDED, $service->run($id));

        $this->assertCount(1, $this->executedStatements);
        $this->assertStringContainsString($this->indexName('year'), $this->executedStatements[0]);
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
        $cancelled = $this->generate($service);
        // the newer migration of the same schema replaces the older one
        $first = $this->generate($service);
        $service->queue($first);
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

    public function testTheLockIsRefreshedAfterEveryStep(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);

        $service->run($id);

        // the migration lock and the write lock of the type
        $this->assertSame([...$this->lockKeys($id), ...$this->lockKeys($id)], $this->refreshedLocks);
    }

    /**
     * @return list<string>
     */
    private function lockKeys(Uuid $id): array
    {
        return ['lock:type-write:Book', 'lock:migration:'.$id->toString()];
    }

    public function testGeneratingCancelsOlderPendingQueuedAndFailedMigrationsOfTheSchema(): void
    {
        $service = $this->createService();
        $pending = $this->generate($service);
        $failed = $this->generate($service);
        $this->assertSame('cancelled', $this->statusOf($pending), 'superseded by the second one');
        $this->markAs($failed, 'failed');
        $queued = $this->generate($service);
        $this->markAs($queued, 'queued');
        $succeeded = $this->generate($service);
        $this->markAs($succeeded, 'succeeded');

        $newest = $this->generate($service);

        $this->assertSame('cancelled', $this->statusOf($failed));
        $this->assertSame('cancelled', $this->statusOf($queued), 'a queued migration would run steps of an older plan');
        $this->assertSame('succeeded', $this->statusOf($succeeded));
        $this->assertSame('pending', $this->statusOf($newest));
    }

    public function testGeneratingLeavesMigrationsAloneWhichAreRunningRightNow(): void
    {
        $service = $this->createService();
        $running = $this->generate($service);
        $this->markAs($running, 'queued');
        // the runner holds the lock of the migration
        $this->locks['lock:migration:'.$running->toString()] = 'runner';

        $this->generate($service);

        $this->assertSame('queued', $this->statusOf($running));
    }

    public function testStatusChangesWaitForTheLockOfTheMigration(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $this->locks['lock:migration:'.$id->toString()] = 'runner';

        foreach ([fn () => $service->queue($id), fn () => $service->cancel($id)] as $change) {
            try {
                $change();
                $this->fail('Expected a conflict.');
            } catch (Client409ConflictException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('pending', $this->statusOf($id));
    }

    public function testTheProgressIsSavedAfterEveryStep(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $saved = [];
        $this->afterStatement = function () use ($id, &$saved): void {
            $steps = $this->elements[$id->toString()]->getProperty('_steps');
            $saved[] = array_column(is_array($steps) ? $steps : [], 'status');
        };

        $service->run($id);

        // when the second statement runs, the success of the first one is stored already
        $this->assertSame(['pending', 'pending'], $saved[0]);
        $this->assertSame(['succeeded', 'pending'], $saved[1]);
    }

    public function testARunWhoseLockExpiredLeavesTheStatusAlone(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->afterStatement = function () use ($id): void {
            // the step took longer than the TTL, another runner marked the migration as interrupted
            $this->locks['lock:migration:'.$id->toString()] = 'other runner';
            $this->elements[$id->toString()]->addProperties(['status' => 'failed', 'error' => 'The migration was interrupted.']);
        };

        $status = $service->run($id);

        $this->assertSame(MigrationStatus::FAILED, $status);
        $this->assertSame('The migration was interrupted.', $this->elements[$id->toString()]->getProperty('error'));
        $this->assertSame('succeeded', $this->elements[$id->toString()]->getProperty('_steps')[0]['status'], 'the progress is kept');
    }

    public function testARunWaitsForTheWriteLockOfTheType(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->locks['lock:type-write:Book'] = 'schema save';

        $this->expectException(Client409ConflictException::class);
        $service->run($id);
    }

    public function testGeneratingWithoutStepsKeepsOlderMigrations(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $this->existingIndices = [
            ['name' => $this->indexName('title'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
            ['name' => $this->indexName('year'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
        ];

        $this->assertNull($service->generate('Book'));
        $this->assertSame('pending', $this->statusOf($id));
    }

    public function testGeneratingCanUseStepsWhichArePlannedAlready(): void
    {
        $service = $this->createService();
        $steps = $service->plan('Book');

        $id = $service->generate('Book', $steps);

        $this->assertNotNull($id);
        $this->assertSame(2, $this->elements[$id->toString()]->getProperty('stepCount'));
    }

    public function testMigrationsOfAnOutdatedSchemaVersionCanNotBeQueuedOrRun(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $this->schema = $this->schema->withVersion(2);
        $this->markAs($id, 'queued');

        foreach ([fn () => $service->run($id)] as $action) {
            try {
                $action();
                $this->fail('Expected a conflict.');
            } catch (Client409ConflictException $exception) {
                $this->assertStringContainsString('schema was changed', $exception->getDetail());
            }
        }
        $this->markAs($id, 'pending');
        try {
            $service->queue($id);
            $this->fail('Expected a conflict.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString('schema was changed', $exception->getDetail());
        }
        $this->assertSame([], $this->executedStatements);
        $this->assertSame([], $this->locks, 'the lock is released');
    }

    public function testQueuedMigrationsOfAnOutdatedSchemaVersionFailInRunQueued(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);
        $this->schema = $this->schema->withVersion(2);

        $this->assertSame(['succeeded' => 0, 'failed' => 1, 'interrupted' => 0], $service->runQueued());

        $this->assertSame('failed', $this->statusOf($id));
        $this->assertSame([], $this->executedStatements);
    }

    public function testBlockingStepsComeFirstWithinEachBackend(): void
    {
        $backend = static function (string $target, array $steps): SchemaBackendInterface {
            return new class($target, $steps) implements SchemaBackendInterface {
                public function __construct(private string $target, private array $steps)
                {
                }

                public function getTarget(): string
                {
                    return $this->target;
                }

                public function plan(SchemaDefinition $schema): array
                {
                    return $this->steps;
                }

                public function isAdditive(array $step): bool
                {
                    return false;
                }

                public function execute(array $step): void
                {
                }

                public function findSchemaProblems(SchemaDefinition $schema): array
                {
                    return [];
                }

                public function hasStoredValues(SchemaDefinition $schema, ?string $property): bool
                {
                    return false;
                }
            };
        };
        $service = $this->createService();
        $reflection = new ReflectionProperty($service, 'schemaBackends');
        $reflection->setValue($service, [
            $backend('a', [['target' => 'a', 'name' => 'a1'], ['target' => 'a', 'name' => 'a2', 'blocking' => true]]),
            $backend('b', [['target' => 'b', 'name' => 'b1'], ['target' => 'b', 'name' => 'b2', 'blocking' => true]]),
        ]);

        // a blocking step of a later backend, e.g. an incompatible Elasticsearch mapping, does not hold back the steps of the
        // backends before it
        $this->assertSame(['a2', 'a1', 'b2', 'b1'], array_column($service->plan('Book'), 'name'));
    }

    public function testStepsWithoutTargetFail(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $node->addProperty('_steps', [['name' => 'x', 'status' => 'pending', 'statement' => 'x']]);
        $service->queue($id);

        $this->assertSame(MigrationStatus::FAILED, $service->run($id));
        $this->assertStringContainsString("Unknown target ''", $node->getProperty('error'));
    }

    public function testStepsWithoutStatementFailAndAreNeverExecuted(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $steps = $node->getProperty('_steps');
        unset($steps[0]['statement']);
        $node->addProperty('_steps', $steps);
        $service->queue($id);

        $this->assertSame(MigrationStatus::FAILED, $service->run($id));
        $this->assertStringContainsString('has no statement', $node->getProperty('error'));
        $this->assertSame([], $this->executedStatements);
    }

    public function testThePlanShowsTheStepsLikeAMigrationStoresThem(): void
    {
        $service = $this->createService();
        $plan = $service->planAsMigrationSteps('Book');
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];

        $this->assertSame($node->getProperty('_steps'), $plan);
        $this->assertStringContainsString('CREATE', $plan[0]['statement']);
        $this->assertFalse($plan[0]['blocking'], 'flags are always stated');
        $this->assertSame('pending', $plan[0]['status']);
        $this->assertNull($plan[0]['error']);
    }

    public function testWithoutStatementsKeepsTheMetadata(): void
    {
        $steps = MigrationService::withoutStatements([['target' => 'mongodb', 'name' => 'a', 'status' => 'succeeded', 'statement' => ['operation' => 'create']], 'invalid']);

        $this->assertSame([['target' => 'mongodb', 'name' => 'a', 'status' => 'succeeded']], $steps);
    }

    public function testBackupLoadPlansRunnableMigrationsAgainAndStripsHistory(): void
    {
        $service = $this->createService();
        // generating cancels the older pending and failed migrations, so the states are set afterwards
        $pending = $this->generate($service);
        $failed = $this->generate($service);
        $succeeded = $this->generate($service);
        $cancelled = $this->generate($service);
        $this->markAs($failed, 'failed');
        $this->markAs($succeeded, 'succeeded');
        $this->markAs($cancelled, 'cancelled');
        $this->markAs($pending, 'pending');
        foreach ([$pending, $failed] as $id) {
            /** @var NodeElement $node */
            $node = $this->elements[$id->toString()];
            $node->addProperty('_steps', [['target' => 'neo4j', 'name' => 'old', 'status' => 'failed', 'error' => 'x', 'statement' => 'MATCH (n) DETACH DELETE n']]);
        }

        $this->assertSame(['replanned' => 2, 'cancelled' => 0], $service->replanAfterBackupLoad());

        foreach ([$pending, $failed] as $id) {
            /** @var NodeElement $node */
            $node = $this->elements[$id->toString()];
            $this->assertSame(2, $node->getProperty('stepCount'));
            foreach ($node->getProperty('_steps') as $step) {
                $this->assertStringStartsWith('CREATE', $step['statement']);
                $this->assertSame('pending', $step['status']);
            }
        }
        $this->assertSame('failed', $this->statusOf($failed));
        $this->assertSame('pending', $this->statusOf($pending));
        foreach ([$succeeded, $cancelled] as $id) {
            /** @var NodeElement $node */
            $node = $this->elements[$id->toString()];
            foreach ($node->getProperty('_steps') as $step) {
                $this->assertArrayNotHasKey('statement', $step);
                $this->assertArrayHasKey('description', $step);
            }
        }
    }

    public function testBackupLoadCancelsMigrationsWithNothingLeftToDo(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $this->existingIndices = [
            ['name' => $this->indexName('title'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
            ['name' => $this->indexName('year'), 'labelsOrTypes' => ['Book'], 'type' => 'RANGE'],
        ];

        $this->assertSame(['replanned' => 0, 'cancelled' => 1], $service->replanAfterBackupLoad());

        $this->assertSame('cancelled', $this->statusOf($id));
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $this->assertStringContainsString('Nothing to do', $node->getProperty('error'));
        $this->assertArrayNotHasKey('statement', $node->getProperty('_steps')[0]);
    }

    public function testBackupLoadCancelsMigrationsOfMissingSchemas(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $node->addProperty('schemaName', 'Gone');

        $this->assertSame(['replanned' => 0, 'cancelled' => 1], $service->replanAfterBackupLoad());
        $this->assertSame('cancelled', $this->statusOf($id));
    }

    private function markAs(Uuid $id, string $status): void
    {
        /** @var NodeElement $node */
        $node = $this->elements[$id->toString()];
        $node->addProperty('status', $status);
    }

    public function testRunOnlyAcceptsPendingAndRetryOnlyFailedMigrations(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);

        // retry is not possible from pending
        try {
            $service->queue($id, MigrationStatus::FAILED);
            $this->fail('Expected a conflict.');
        } catch (Client409ConflictException) {
            $this->assertSame('pending', $this->statusOf($id));
        }

        // run is possible from pending, and not again once the migration is queued
        $service->queue($id, MigrationStatus::PENDING);
        $this->assertSame('queued', $this->statusOf($id));
        foreach ([MigrationStatus::PENDING, MigrationStatus::FAILED] as $required) {
            try {
                $service->queue($id, $required);
                $this->fail('Expected a conflict.');
            } catch (Client409ConflictException) {
                $this->addToAssertionCount(1);
            }
        }

        // failed migrations are retried, but can't be run
        $this->failingStatement = $this->indexName('title');
        $this->assertSame(MigrationStatus::FAILED, $service->run($id));
        try {
            $service->queue($id, MigrationStatus::PENDING);
            $this->fail('Expected a conflict.');
        } catch (Client409ConflictException) {
            $this->assertSame('failed', $this->statusOf($id));
        }
        $service->queue($id, MigrationStatus::FAILED);
        $this->assertSame('queued', $this->statusOf($id));
    }

    public function testQueuedMigrationsAreAnnouncedAfterTheLockIsReleased(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);

        $service->queue($id);

        $this->assertSame([[RabbitMQQueueType::MIGRATION_QUEUE, ['migrationId' => $id->toString()]]], $this->published);
        $this->assertSame([false], $this->publishedWhileLocked);
    }

    public function testMigrationsAreQueuedEvenIfTheAnnouncementFails(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $this->queueIsDown = true;

        $service->queue($id);

        $this->assertSame('queued', $this->statusOf($id), 'the sweep of migration:run runs it');
    }

    public function testAnnouncedMigrationsAreRunAndOutdatedAnnouncementsAreSkipped(): void
    {
        $service = $this->createService();
        $id = $this->generate($service);
        $service->queue($id);

        $this->assertSame(MigrationStatus::SUCCEEDED, $service->runAnnounced($id));
        $this->assertNull($service->runAnnounced($id), 'the same message again, the migration is not queued anymore');
        $this->assertNull($service->runAnnounced(Uuid::generate()), 'a migration which does not exist');
    }
}
