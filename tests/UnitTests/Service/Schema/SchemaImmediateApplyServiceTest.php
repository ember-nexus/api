<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Contract\SchemaBackendInterface;
use App\Service\Schema\Backend\ElasticsearchSchemaBackend;
use App\Service\Schema\Backend\MongoSchemaBackend;
use App\Service\Schema\Backend\Neo4jSchemaBackend;
use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Service\Schema\MongoMigrationPlanner;
use App\Service\Schema\SchemaImmediateApplyService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;

#[Small]
#[CoversClass(SchemaImmediateApplyService::class)]
#[CoversClass(ElasticsearchSchemaBackend::class)]
#[CoversClass(MongoSchemaBackend::class)]
#[CoversClass(Neo4jSchemaBackend::class)]
class SchemaImmediateApplyServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var list<array<string, mixed>> */
    private array $executed = [];

    /**
     * @param list<array<string, mixed>> $steps
     * @param list<string>               $additiveActions
     */
    private function backend(string $target, array $steps, array $additiveActions, ?RuntimeException $failure = null): SchemaBackendInterface
    {
        $test = $this;
        $backend = $this->prophesize(SchemaBackendInterface::class);
        $backend->getTarget()->willReturn($target);
        $backend->plan(Argument::any())->willReturn($steps);
        $backend->isAdditive(Argument::any())->will(fn (array $args): bool => in_array($args[0]['action'], $additiveActions, true));
        $backend->execute(Argument::any())->will(function (array $args) use ($test, $failure): void {
            if (null !== $failure) {
                throw $failure;
            }
            $test->executed[] = $args[0];
        });

        return $backend->reveal();
    }

    private function schema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book');
    }

    public function testAdditiveStepsAreExecutedAndTheOthersSkipped(): void
    {
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create'], ['action' => 'other']], ['create']),
            $this->backend('mongodb', [['action' => 'create-index']], ['create-collection']),
        ], $this->prophesize(LoggerInterface::class)->reveal());

        $this->assertSame(1, $service->apply($this->schema()));
        $this->assertSame([['action' => 'create']], $this->executed);
    }

    public function testLockIsRefreshedBeforeEveryBackendAndStep(): void
    {
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create'], ['action' => 'add']], ['create', 'add']),
            $this->backend('mongodb', [['action' => 'create']], ['create']),
        ], $this->prophesize(LoggerInterface::class)->reveal());
        $refreshes = 0;

        $this->assertSame(3, $service->apply($this->schema(), function () use (&$refreshes): bool {
            ++$refreshes;

            return true;
        }));
        $this->assertSame(5, $refreshes, 'two backends and three steps');
    }

    public function testNothingIsAppliedAfterTheLockIsLost(): void
    {
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create'], ['action' => 'add']], ['create', 'add']),
            $this->backend('mongodb', [['action' => 'create']], ['create']),
        ], $this->prophesize(LoggerInterface::class)->reveal());
        $refreshes = 0;

        // backend, first step, then lost before the second step
        $this->assertSame(1, $service->apply($this->schema(), function () use (&$refreshes): bool {
            return ++$refreshes <= 2;
        }));
        $this->assertSame([['action' => 'create']], $this->executed);
        $this->assertSame(3, $refreshes, 'the remaining backend is not asked again');
    }

    public function testNothingIsAppliedWithoutTheLock(): void
    {
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create']], ['create']),
        ], $this->prophesize(LoggerInterface::class)->reveal());

        $this->assertSame(0, $service->apply($this->schema(), static fn (): bool => false));
        $this->assertSame([], $this->executed);
    }

    public function testBackendsWithBlockingStepsAreNotTouched(): void
    {
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create'], ['action' => 'incompatible', 'blocking' => true]], ['create']),
            $this->backend('mongodb', [['action' => 'create']], ['create']),
        ], $this->prophesize(LoggerInterface::class)->reveal());

        $this->assertSame(1, $service->apply($this->schema()));
        $this->assertSame([['action' => 'create']], $this->executed);
    }

    public function testFailuresAreLoggedAndTheNextBackendIsStillApplied(): void
    {
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::type('string'), Argument::that(fn (array $context): bool => 'elasticsearch' === $context['target'] && 'Book' === $context['schema']))->shouldBeCalledOnce();
        $service = new SchemaImmediateApplyService([
            $this->backend('elasticsearch', [['action' => 'create']], ['create'], new RuntimeException('Elasticsearch is down')),
            $this->backend('mongodb', [['action' => 'create']], ['create']),
        ], $logger->reveal());

        $this->assertSame(1, $service->apply($this->schema()));
    }

    public function testPlanningFailuresAreLogged(): void
    {
        $backend = $this->prophesize(SchemaBackendInterface::class);
        $backend->getTarget()->willReturn('mongodb');
        $backend->plan(Argument::any())->willThrow(new RuntimeException('MongoDB is down'));
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::cetera())->shouldBeCalledOnce();

        $this->assertSame(0, (new SchemaImmediateApplyService([$backend->reveal()], $logger->reveal()))->apply($this->schema()));
    }

    public function testTheDefaultSchemaHasNothingToApply(): void
    {
        $backend = $this->prophesize(SchemaBackendInterface::class);
        $backend->plan(Argument::any())->shouldNotBeCalled();

        $this->assertSame(0, (new SchemaImmediateApplyService([$backend->reveal()], $this->prophesize(LoggerInterface::class)->reveal()))->apply(new SchemaDefinition(ElementKind::DEFAULT, 'default')));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function additiveActions(): iterable
    {
        yield 'elasticsearch create index' => ['elasticsearch', ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, true];
        yield 'elasticsearch update mapping' => ['elasticsearch', ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING, true];
        yield 'elasticsearch incompatible mapping' => ['elasticsearch', ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING, false];
        yield 'mongodb create collection' => ['mongodb', MongoMigrationPlanner::ACTION_CREATE_COLLECTION, true];
        yield 'mongodb update validator' => ['mongodb', MongoMigrationPlanner::ACTION_UPDATE_VALIDATOR, true];
        yield 'mongodb remove validator' => ['mongodb', MongoMigrationPlanner::ACTION_REMOVE_VALIDATOR, false];
        yield 'mongodb create index' => ['mongodb', MongoMigrationPlanner::ACTION_CREATE_INDEX, false];
        yield 'mongodb drop index' => ['mongodb', MongoMigrationPlanner::ACTION_DROP_INDEX, false];
        yield 'neo4j create index' => ['neo4j', 'create-index', false];
    }

    #[DataProvider('additiveActions')]
    public function testActionsWhichAreAdditive(string $target, string $action, bool $expected): void
    {
        $backend = match ($target) {
            'elasticsearch' => (new ReflectionClass(ElasticsearchSchemaBackend::class))->newInstanceWithoutConstructor(),
            'mongodb' => (new ReflectionClass(MongoSchemaBackend::class))->newInstanceWithoutConstructor(),
            default => (new ReflectionClass(Neo4jSchemaBackend::class))->newInstanceWithoutConstructor(),
        };

        $this->assertSame($expected, $backend->isAdditive(['action' => $action]));
        $this->assertSame($target, $backend->getTarget());
    }
}
