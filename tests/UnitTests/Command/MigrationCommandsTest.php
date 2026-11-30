<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command;

use App\Command\MigrationGenerateCommand;
use App\Command\MigrationRunCommand;
use App\Service\CronExecutionGateService;
use App\Service\Schema\MigrationService;
use App\Service\Schema\SchemaService;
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
        $migrations->generate('Book')->willReturn($id)->shouldBeCalledOnce();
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
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $this->prophesize(CronExecutionGateService::class)->reveal()));

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => $id->toString()]));
        $this->assertStringContainsString('failed', $tester->getDisplay());
    }

    public function testRunOfQueuedMigrationsHonoursTheCronGate(): void
    {
        $migrations = $this->prophesize(MigrationService::class);
        $migrations->runQueued(Argument::any())->shouldNotBeCalled();
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn(true);
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $gate->reveal()));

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
        $tester = new CommandTester(new MigrationRunCommand($migrations->reveal(), $gate->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString($id->toString().': succeeded', $tester->getDisplay());
        $this->assertStringContainsString('1 succeeded, 0 failed, 0 interrupted', $tester->getDisplay());
    }
}
