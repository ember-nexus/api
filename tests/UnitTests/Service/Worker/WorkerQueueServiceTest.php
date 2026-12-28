<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerQueueService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use RuntimeException;

#[Small]
#[CoversClass(WorkerQueueService::class)]
class WorkerQueueServiceTest extends TestCase
{
    use ProphecyTrait;

    /** @var list<bool> whether the queue exists, per published message */
    private array $queueExists = [];
    private int $published = 0;
    private int $declared = 0;

    private function createChannel(): ObjectProphecy
    {
        $listener = null;
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->is_open()->willReturn(true);
        $channel->confirm_select()->will(static function (): void {});
        $channel->set_nack_handler(Argument::any())->will(static function (): void {});
        $channel->set_return_listener(Argument::any())->will(function (array $arguments) use (&$listener): void {
            $listener = $arguments[0];
        });
        $test = $this;
        $channel->basic_publish(Argument::cetera())->will(function () use ($test): void {
            ++$test->published;
        });
        $channel->wait_for_pending_acks_returns(Argument::any())->will(function () use ($test, &$listener): void {
            if (false === array_shift($test->queueExists)) {
                $listener();
            }
        });
        $channel->queue_declare(Argument::cetera())->will(function () use ($test): void {
            ++$test->declared;
        });
        $channel->close()->will(static function (): void {});

        return $channel;
    }

    private function createService(): WorkerQueueService
    {
        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($this->createChannel()->reveal());

        return new WorkerQueueService($connection->reveal(), new EmberNexusConfiguration(), new NullLogger());
    }

    public function testPublishingToAnExistingQueueDeclaresNothing(): void
    {
        $this->queueExists = [true, true];
        $service = $this->createService();

        $service->publishJob('worker-1', 'normal', []);
        $service->publishJob('worker-1', 'normal', []);

        self::assertSame([2, 0], [$this->published, $this->declared]);
    }

    public function testAMissingQueueIsDeclaredAndTheMessagePublishedAgain(): void
    {
        $this->queueExists = [false, true];

        $this->createService()->publishJob('worker-1', 'normal', []);

        self::assertSame([2, 1], [$this->published, $this->declared]);
    }

    public function testAMessageWhichStillHasNoQueueIsAnError(): void
    {
        $this->queueExists = [false, false];

        $this->expectException(RuntimeException::class);
        $this->createService()->publishJob('worker-1', 'normal', []);
    }
}
