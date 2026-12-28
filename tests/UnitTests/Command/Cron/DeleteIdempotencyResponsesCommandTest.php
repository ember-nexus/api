<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command\Cron;

use App\Command\Cron\DeleteIdempotencyResponsesCommand;
use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\IdempotencyResponseStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Small]
#[CoversClass(DeleteIdempotencyResponsesCommand::class)]
class DeleteIdempotencyResponsesCommandTest extends TestCase
{
    use ProphecyTrait;

    private function runCommand(bool $skip, IdempotencyResponseStore $store): CommandTester
    {
        $gate = $this->prophesize(CronExecutionGateService::class);
        $gate->shouldSkipExecution()->willReturn($skip);
        $timeBudget = $this->prophesize(CronTimeBudgetService::class);
        $timeBudget->getDeadline()->willReturn(null);
        $commandTester = new CommandTester(new DeleteIdempotencyResponsesCommand($gate->reveal(), $timeBudget->reveal(), $store));
        $commandTester->execute([]);

        return $commandTester;
    }

    public function testExpiredResponsesAreDeleted(): void
    {
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->deleteExpired(null)->willReturn(7)->shouldBeCalledOnce();

        $commandTester = $this->runCommand(false, $store->reveal());

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Deleted 7 expired response(s).', $commandTester->getDisplay());
    }

    public function testSkippedRunDeletesNothing(): void
    {
        $store = $this->prophesize(IdempotencyResponseStore::class);
        $store->deleteExpired(Argument::cetera())->shouldNotBeCalled();

        $this->assertSame(Command::SUCCESS, $this->runCommand(true, $store->reveal())->getStatusCode());
    }
}
