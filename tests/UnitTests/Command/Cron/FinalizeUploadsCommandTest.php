<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command\Cron;

use App\Command\Cron\FinalizeUploadsCommand;
use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\QueueService;
use App\Service\UploadFinalizationService;
use App\Type\RabbitMQQueueType;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Small]
#[CoversClass(FinalizeUploadsCommand::class)]
class FinalizeUploadsCommandTest extends TestCase
{
    use ProphecyTrait;

    private const string UPLOAD_ID = '02IiNr0G8viOVKjxnRNk163IJyKc3ShnMAwuH';

    private ObjectProphecy $queueService;
    private ObjectProphecy $uploadFinalizationService;

    private function buildCommand(bool $isCronDisabled = false, ?int $deadline = null): FinalizeUploadsCommand
    {
        $cronExecutionGateService = $this->prophesize(CronExecutionGateService::class);
        $cronExecutionGateService->shouldSkipExecution()->willReturn($isCronDisabled);

        $cronTimeBudgetService = $this->prophesize(CronTimeBudgetService::class);
        $cronTimeBudgetService->getDeadline()->willReturn($deadline);

        $this->queueService = $this->prophesize(QueueService::class);
        $this->uploadFinalizationService = $this->prophesize(UploadFinalizationService::class);

        return new FinalizeUploadsCommand(
            $cronExecutionGateService->reveal(),
            $cronTimeBudgetService->reveal(),
            $this->queueService->reveal(),
            $this->uploadFinalizationService->reveal()
        );
    }

    public function testCommandStopsEarlyIfCronIsDisabled(): void
    {
        $command = $this->buildCommand(isCronDisabled: true);
        $this->queueService->consumeQueue(Argument::cetera())->shouldNotBeCalled();
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->shouldNotBeCalled();

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cron is disabled', $commandTester->getDisplay());
    }

    public function testInteractiveRunDrainsTheQueue(): void
    {
        $command = $this->buildCommand(deadline: null);
        $this->queueService->consumeQueue(Argument::is(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE), Argument::type('callable'), null, Argument::type('callable'))
            ->shouldBeCalledOnce()
            ->willReturn(0);
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->shouldNotBeCalled();

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Finalized 0 upload(s).', $commandTester->getDisplay());
    }

    public function testDrainOptionDrainsTheQueueWithDeadline(): void
    {
        $deadline = time() + 100;
        $command = $this->buildCommand(deadline: $deadline);
        $this->queueService->consumeQueue(Argument::is(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE), Argument::type('callable'), $deadline, Argument::type('callable'))
            ->shouldBeCalledOnce()
            ->willReturn(2);
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->shouldNotBeCalled();

        $commandTester = new CommandTester($command);
        $commandTester->execute(['--drain' => true]);

        $this->assertStringContainsString('Finalized 2 upload(s).', $commandTester->getDisplay());
    }

    public function testScheduledRunWaitsForUploadsUntilTheDeadline(): void
    {
        $deadline = time() + 100;
        $command = $this->buildCommand(deadline: $deadline);
        $this->queueService->consumeQueueUntilDeadline(Argument::is(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE), Argument::type('callable'), $deadline, Argument::type('callable'))
            ->shouldBeCalledOnce()
            ->willReturn(1);
        $this->queueService->consumeQueue(Argument::cetera())->shouldNotBeCalled();

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $this->assertStringContainsString('Finalized 1 upload(s).', $commandTester->getDisplay());
    }

    public function testCommandFinalizesTheUploadOfEachQueuedMessage(): void
    {
        $command = $this->buildCommand(deadline: time() + 100);
        $this->uploadFinalizationService->finalize(Argument::that(fn ($id) => self::UPLOAD_ID === $id->toString()))->shouldBeCalledOnce();
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->will(function ($args) {
            $args[1](['uploadId' => self::UPLOAD_ID]);

            return 1;
        });

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $this->assertStringContainsString(sprintf('Finalized upload %s.', self::UPLOAD_ID), $commandTester->getDisplay());
    }

    public function testDroppedMessageMarksTheUploadAsFailed(): void
    {
        $command = $this->buildCommand(deadline: time() + 100);
        $this->uploadFinalizationService->markUploadAsFailedAfterGivingUp(Argument::that(fn ($id) => self::UPLOAD_ID === $id->toString()))->shouldBeCalledOnce();
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->will(function ($args) {
            $args[3](['uploadId' => self::UPLOAD_ID]);

            return 0;
        });

        (new CommandTester($command))->execute([]);
    }

    public function testCommandThrowsIfMessageHasNoUploadId(): void
    {
        $command = $this->buildCommand(deadline: time() + 100);
        $this->uploadFinalizationService->finalize(Argument::any())->shouldNotBeCalled();
        $this->queueService->consumeQueueUntilDeadline(Argument::cetera())->will(function ($args) {
            $args[1]([]);

            return 0;
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Expected queue message to contain a string 'uploadId', got null.");
        (new CommandTester($command))->execute([]);
    }
}
