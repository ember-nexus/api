<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command;

use App\Command\MigrationGenerateCommand;
use App\Command\MigrationListenCommand;
use App\Command\MigrationRunCommand;
use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\MaintenanceLockService;
use App\Service\QueueService;
use App\Service\Schema\MigrationService;
use App\Service\Schema\SchemaService;
use App\Type\MaintenanceLockType;
use App\Type\RabbitMQQueueType;
use App\Type\Schema\MigrationStatus;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Small]
#[CoversClass(MigrationGenerateCommand::class)]
#[CoversClass(MigrationRunCommand::class)]
#[CoversClass(MigrationListenCommand::class)]
class MigrationCommandsTest extends TestCase
{
    use ProphecyTrait;

    private const array STEP = ['action' => 'create-index', 'name' => 'i', 'description' => 'Create an index.', 'statement' => 'x'];

    public function testGenerateForAllSchemasQueuesOnRequest(): void
    {
        $id = Uuid::generate();
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->plan('Book')->willReturn([self::STEP]);
        $migrations->plan('Empty')->willReturn([]);
        $migrations->generate('Book', [self::STEP])->willReturn($id)->shouldBeCalledOnce();
        $migrations->generate('Empty')->shouldNotBeCalled();
        $migrations->queue($id)->shouldBeCalledOnce();
        $schemas = $this->prophesize(SchemaService::class);
        $schemas->listNames()->willReturn(['Book', 'Empty']);
        $tester = new CommandTester(new MigrationGenerateCommand($migrations->reveal(), $schemas->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--queue' => true]));
        $this->assertStringContainsString('Create an index.', $tester->getDisplay());
        $this->assertStringContainsString($id->toString(), $tester->getDisplay());
        $this->assertStringContainsString('Generated 1 migrations.', $tester->getDisplay());
    }

    public function testGenerateForOneTypeAndDryRun(): void
    {
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->plan('Book')->willReturn([self::STEP]);
        $migrations->generate(Argument::any())->shouldNotBeCalled();
        $tester = new CommandTester(new MigrationGenerateCommand($migrations->reveal(), $this->prophesize(SchemaService::class)->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['type' => 'Book', '--dry-run' => true]));
        $this->assertStringContainsString('Dry run', $tester->getDisplay());
    }

    public function testRunOfAGivenMigrationReturnsTheOutcome(): void
    {
        $id = Uuid::generate();
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->run(Argument::that(static fn (Uuid $given): bool => $given->toString() === $id->toString()), true)->willReturn(MigrationStatus::FAILED);
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $this->prophesize(CronExecutionGateService::class)->reveal(), $this->createMaintenanceLockService(false)));

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => $id->toString()]));
        $this->assertStringContainsString('failed', $tester->getDisplay());
    }

    public function testRunOfAGivenMigrationWaitsForBackupLoadsAndResets(): void
    {
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->run(Argument::cetera())->shouldNotBeCalled();
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $this->prophesize(CronExecutionGateService::class)->reveal(), $this->createMaintenanceLockService(true)));

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => Uuid::generate()->toString()]));
        $this->assertStringContainsString('backup load or database reset is running', $tester->getDisplay());
    }

    private function createMaintenanceLockService(bool $held): MaintenanceLockService
    {
        $maintenanceLockService = $this->prophesize(MaintenanceLockService::class);
        $maintenanceLockService->isHeld(MaintenanceLockType::DATABASE)->willReturn($held);

        return $maintenanceLockService->reveal();
    }

    public function testRunOfQueuedMigrationsHonoursTheCronGate(): void
    {
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->runQueued(Argument::any())->shouldNotBeCalled();
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn(true);
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $gate->reveal(), $this->createMaintenanceLockService(false)));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('terminates early', $tester->getDisplay());
    }

    public function testRunOfQueuedMigrationsReportsTheResult(): void
    {
        $id = Uuid::generate();
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->runQueued(Argument::any())->will(function (array $args) use ($id): array {
            $args[0]($id, MigrationStatus::SUCCEEDED);

            return ['succeeded' => 1, 'failed' => 0, 'interrupted' => 0];
        });
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn(false);
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $gate->reveal(), $this->createMaintenanceLockService(false)));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString($id->toString().': succeeded', $tester->getDisplay());
        $this->assertStringContainsString('1 succeeded, 0 failed, 0 interrupted', $tester->getDisplay());
    }

    public function testListenRunsAnnouncedMigrations(): void
    {
        $id = Uuid::generate();
        $skipped = Uuid::generate();
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->runAnnounced(Argument::that(static fn (Uuid $given): bool => $given->toString() === $id->toString()))->willReturn(MigrationStatus::SUCCEEDED);
        $migrations->runAnnounced(Argument::that(static fn (Uuid $given): bool => $given->toString() === $skipped->toString()))->willReturn(null);
        $queue = $this->prophesize(QueueService::class);
        $queue->consumeQueueUntilDeadline(RabbitMQQueueType::MIGRATION_QUEUE, Argument::type('callable'), 1000)->will(function (array $args) use ($id, $skipped): int {
            $args[1](['migrationId' => $id->toString()]);
            $args[1](['migrationId' => $skipped->toString()]);

            return 2;
        });
        $tester = new CommandTester(new MigrationListenCommand($this->createGate(false), $this->createBudget(1000), $queue->reveal(), $migrations->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString($id->toString().': succeeded', $tester->getDisplay());
        $this->assertStringContainsString($skipped->toString().': skipped', $tester->getDisplay());
        $this->assertStringContainsString('Handled 2 announced migration(s).', $tester->getDisplay());
    }

    public function testListenDrainsTheQueueWhenAskedToOrWhenRunInteractively(): void
    {
        foreach ([[['--drain' => true], 1000], [[], null]] as [$options, $deadline]) {
            $queue = $this->prophesize(QueueService::class);
            $queue->consumeQueue(RabbitMQQueueType::MIGRATION_QUEUE, Argument::type('callable'), $deadline)->willReturn(0)->shouldBeCalledOnce();
            $queue->consumeQueueUntilDeadline(Argument::cetera())->shouldNotBeCalled();
            $tester = new CommandTester(new MigrationListenCommand($this->createGate(false), $this->createBudget($deadline), $queue->reveal(), $this->prophesize(MigrationService::class)->reveal()));

            $this->assertSame(Command::SUCCESS, $tester->execute($options));
        }
    }

    public function testListenHonoursTheCronGate(): void
    {
        $queue = $this->prophesize(QueueService::class);
        $queue->consumeQueue(Argument::cetera())->shouldNotBeCalled();
        $queue->consumeQueueUntilDeadline(Argument::cetera())->shouldNotBeCalled();
        $tester = new CommandTester(new MigrationListenCommand($this->createGate(true), $this->createBudget(1000), $queue->reveal(), $this->prophesize(MigrationService::class)->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('terminates early', $tester->getDisplay());
    }

    private function createGate(bool $skip): CronExecutionGateService
    {
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn($skip);

        return $gate->reveal();
    }

    private function createBudget(?int $deadline): CronTimeBudgetService
    {
        $budget = $this->prophesize(CronTimeBudgetService::class);
        $budget->getDeadline()->willReturn($deadline);

        return $budget->reveal();
    }
}
