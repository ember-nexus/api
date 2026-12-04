<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command;

use App\Command\SchemaSyncCommand;
use App\Service\CronExecutionGateService;
use App\Service\Schema\SchemaService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Small]
#[CoversClass(SchemaSyncCommand::class)]
class SchemaSyncCommandTest extends TestCase
{
    use ProphecyTrait;

    public function testDoesNothingIfCronIsSkipped(): void
    {
        $service = $this->prophesize(SchemaService::class);
        $service->sync(Argument::any())->shouldNotBeCalled();
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn(true);
        $tester = new CommandTester(new SchemaSyncCommand($service->reveal(), $gate->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('terminates early', $tester->getDisplay());
    }

    public function testReportsTheResult(): void
    {
        $service = $this->prophesize(SchemaService::class);
        $service->sync(Argument::any())->will(function (array $args): array {
            $args[0]('Book');

            return ['created' => 2, 'updated' => 1, 'unchanged' => 7];
        });
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn(false);
        $tester = new CommandTester(new SchemaSyncCommand($service->reveal(), $gate->reveal()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('+ Book', $display);
        $this->assertStringContainsString('2 schemas created, 1 built-in schemas repaired, 7 were up to date', $display);
    }
}
