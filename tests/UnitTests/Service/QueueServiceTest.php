<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\QueueConsumerStopException;
use App\Exception\QueueMessageDeferredException;
use App\Service\QueueService;
use App\Type\RabbitMQQueueType;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
#[Small]
#[CoversClass(QueueService::class)]
class QueueServiceTest extends TestCase
{
    use ProphecyTrait;

    public function testPublishEventPublishesJsonEncodedMessageAndClosesChannel(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"abc"}' === $message->getBody()
                && AMQPMessage::DELIVERY_MODE_PERSISTENT === $message->get('delivery_mode')),
            '',
            'ELASTICSEARCH_REINDEX_FILE'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->publishEvent(RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE, ['elementId' => 'abc']);
    }

    public function testConsumeQueueReturnsZeroForEmptyQueueWithoutCallingHandler(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->shouldBeCalledOnce()->willReturn(null);
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                $this->fail('Handler should not be called for an empty queue.');
            }
        );

        $this->assertSame(0, $processedMessages);
    }

    public function testConsumeQueueDrainsAllMessagesAndAcknowledgesEach(): void
    {
        $message1 = new AMQPMessage('{"elementId":"1"}');
        $message2 = new AMQPMessage('{"elementId":"2"}');

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->willReturn($message1, $message2, null);
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $message1->setChannel($channel->reveal());
        $message2->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);

        $handledElementIds = [];

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (array $eventData) use (&$handledElementIds): void {
                $handledElementIds[] = $eventData['elementId'];
            }
        );

        $this->assertSame(2, $processedMessages);
        $this->assertSame(['1', '2'], $handledElementIds);
    }

    public function testConsumeQueueRequeuesFailingMessageWithIncreasedTryCounterAfterDrainingQueue(): void
    {
        $failingMessage = new AMQPMessage('{"elementId":"bad"}');
        $goodMessage = new AMQPMessage('{"elementId":"good"}');

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->shouldBeCalledTimes(3)->willReturn($failingMessage, $goodMessage, null);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"bad"}' === $message->getBody()
                && 1 === $message->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'ELASTICSEARCH_REINDEX_FILE'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();
        $failingMessage->setChannel($channel->reveal());
        $goodMessage->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('try 1 of 3'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (array $eventData): void {
                if ('bad' === $eventData['elementId']) {
                    throw new RuntimeException('boom');
                }
            }
        );

        $this->assertSame(1, $processedMessages);
    }

    public function testConsumeQueueDropsMessageAfterThirdFailedTry(): void
    {
        $message = new AMQPMessage('{"elementId":"bad"}', [
            'application_headers' => new AMQPTable(['x-try-count' => 2]),
        ]);

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->willReturn($message, null);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();
        $message->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('Dropping message'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $this->assertSame(0, $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            }
        ));
    }

    public function testPublishEventDeclaresBoundedLengthQueueWithDeadLetterArgumentsForOwnershipQueue(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->queue_declare('ELASTICSEARCH_UPDATE_OWNERSHIP', false, true, false, false, false, Argument::that(
            function (AMQPTable $table) {
                $data = $table->getNativeData();

                return 100_000 === $data['x-max-length']
                    && '' === $data['x-dead-letter-exchange']
                    && 'ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter' === $data['x-dead-letter-routing-key'];
            }
        ))->shouldBeCalledOnce();
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => AMQPMessage::DELIVERY_MODE_PERSISTENT === $message->get('delivery_mode')),
            '',
            'ELASTICSEARCH_UPDATE_OWNERSHIP'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->publishEvent(RabbitMQQueueType::ELASTICSEARCH_UPDATE_OWNERSHIP_QUEUE, ['relationId' => 'abc']);
    }

    public function testDeclareQueueRecoversFromPreconditionFailedForBoundedLengthQueueByRedeclaringOnAFreshChannel(): void
    {
        $failingChannel = $this->prophesize(AMQPChannel::class);
        $failingChannel->queue_declare('ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter', false, true, false, false, false, Argument::type(AMQPTable::class))
            ->willThrow(new AMQPProtocolChannelException(406, 'PRECONDITION_FAILED', [10, 50]));

        $freshChannel = $this->prophesize(AMQPChannel::class);
        $freshChannel->queue_delete('ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter')->shouldBeCalledOnce();
        $freshChannel->queue_delete('ELASTICSEARCH_UPDATE_OWNERSHIP')->shouldBeCalledOnce();
        $freshChannel->queue_declare('ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $freshChannel->queue_declare('ELASTICSEARCH_UPDATE_OWNERSHIP', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $freshChannel->basic_publish(Argument::cetera())->shouldBeCalledOnce();
        $freshChannel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($failingChannel->reveal(), $freshChannel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('ELASTICSEARCH_UPDATE_OWNERSHIP'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $queueService->publishEvent(RabbitMQQueueType::ELASTICSEARCH_UPDATE_OWNERSHIP_QUEUE, ['relationId' => 'abc']);
    }

    public function testDeclareQueueRecoversFromPreconditionFailedForUnboundedQueueByRedeclaringOnAFreshChannel(): void
    {
        $failingChannel = $this->prophesize(AMQPChannel::class);
        $failingChannel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))
            ->willThrow(new AMQPProtocolChannelException(406, 'PRECONDITION_FAILED', [10, 50]));

        $freshChannel = $this->prophesize(AMQPChannel::class);
        $freshChannel->queue_delete('ELASTICSEARCH_REINDEX_FILE')->shouldBeCalledOnce();
        $freshChannel->queue_declare('ELASTICSEARCH_REINDEX_FILE', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $freshChannel->basic_publish(Argument::cetera())->shouldBeCalledOnce();
        $freshChannel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($failingChannel->reveal(), $freshChannel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('ELASTICSEARCH_REINDEX_FILE'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $queueService->publishEvent(RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE, ['elementId' => 'abc']);
    }

    public function testPublishEventSetsTimestampProperty(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => $message->has('timestamp') && is_int($message->get('timestamp'))),
            '',
            'ELASTICSEARCH_REINDEX_FILE'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->publishEvent(RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE, ['elementId' => 'abc']);
    }

    public function testConsumeQueueStopsBeforeFetchingOnceDeadlineHasPassed(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                $this->fail('Handler should not be called once the deadline has already passed.');
            },
            time() - 1
        );

        $this->assertSame(0, $processedMessages);
    }

    public function testConsumeQueueGivesBackMessagePublishedAfterThisRunStartedWithoutTouchingTryCount(): void
    {
        $futureMessage = new AMQPMessage('{"elementId":"future"}', ['timestamp' => time() + 3600]);

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->shouldBeCalledOnce()->willReturn($futureMessage);
        $channel->basic_nack(Argument::any(), false, true)->shouldBeCalledOnce();
        $channel->basic_ack(Argument::cetera())->shouldNotBeCalled();
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();
        $futureMessage->setChannel($channel->reveal());

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                $this->fail('Handler should not be called for a message published after this run started.');
            }
        );

        $this->assertSame(0, $processedMessages);
    }

    public function testConsumeQueueProcessesMessageWithMissingTimestampAsOldEnough(): void
    {
        $message = new AMQPMessage('{"elementId":"1"}');

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->willReturn($message, null);
        $channel->basic_nack(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();
        $message->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $handled = false;
        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processedMessages = $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function () use (&$handled): void {
                $handled = true;
            }
        );

        $this->assertTrue($handled);
        $this->assertSame(1, $processedMessages);
    }

    public function testConsumeQueueRetryRepublishAlsoCarriesAFreshTimestamp(): void
    {
        $failingMessage = new AMQPMessage('{"elementId":"bad"}', ['timestamp' => time() - 3600]);

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->willReturn($failingMessage, null);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => $message->has('timestamp') && $message->get('timestamp') >= time() - 1),
            '',
            'ELASTICSEARCH_REINDEX_FILE'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();
        $failingMessage->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            }
        );
    }

    public function testConsumeQueueTreatsMalformedJsonAsFailedMessage(): void
    {
        $message = new AMQPMessage('not json');

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->willReturn($message, null);
        $channel->basic_publish(Argument::cetera())->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();
        $message->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::any())->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $this->assertSame(0, $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                $this->fail('Handler must not be called for undecodable messages.');
            }
        ));
    }

    public function testConsumeQueueCallsOnDroppedWithEventDataOfDroppedMessage(): void
    {
        $message = new AMQPMessage('{"uploadId":"bad"}', ['application_headers' => new AMQPTable(['x-try-count' => 2])]);

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('UPLOAD_FINALIZATION')->willReturn($message, null);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();
        $message->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $dropped = [];
        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->consumeQueue(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            },
            null,
            function (array $eventData) use (&$dropped): void {
                $dropped[] = $eventData;
            }
        );

        $this->assertSame([['uploadId' => 'bad']], $dropped);
    }

    public function testFailingOnDroppedIsLoggedAndDoesNotAbortTheQueue(): void
    {
        $message = new AMQPMessage('not json', ['application_headers' => new AMQPTable(['x-try-count' => 2])]);

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('UPLOAD_FINALIZATION')->willReturn($message, null);
        $channel->close()->shouldBeCalledOnce();
        $message->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('Dropping message'))->shouldBeCalledOnce();
        $logger->error(Argument::containingString('Failed to handle dropped message'))->shouldBeCalledOnce();

        $onDroppedCalled = false;
        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $queueService->consumeQueue(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            },
            null,
            function () use (&$onDroppedCalled): void {
                $onDroppedCalled = true;
            }
        );

        // the body is not decodable, so the callback is never reached and the problem is logged instead
        $this->assertFalse($onDroppedCalled);
    }

    /**
     * Prepares a channel on which the given messages are delivered, one per wait() call, followed by a timeout.
     *
     * @param AMQPMessage[] $messages
     */
    private function buildConsumingChannel(array $messages): ObjectProphecy
    {
        $state = new stdClass();
        $state->delivered = 0;
        $state->callback = null;
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('UPLOAD_FINALIZATION', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_qos(0, 1, false)->shouldBeCalledOnce();
        $channel->basic_consume('UPLOAD_FINALIZATION', '', false, false, false, false, Argument::type('callable'))->will(function ($args) use ($state) {
            $state->callback = $args[6];

            return 'tag';
        });
        $channel->is_consuming()->willReturn(true);
        $channel->wait(null, false, Argument::type('int'))->will(function () use ($messages, $state) {
            $message = $messages[$state->delivered++] ?? null;
            if (null === $message) {
                throw new AMQPTimeoutException('timeout');
            }
            ($state->callback)($message);

            return null;
        });
        $channel->close()->shouldBeCalledOnce();
        foreach ($messages as $message) {
            $message->setChannel($channel->reveal());
        }

        return $channel;
    }

    public function testConsumeQueueUntilDeadlineHandlesMessagesAsTheyArriveAndAcknowledgesThem(): void
    {
        $first = new AMQPMessage('{"uploadId":"one"}');
        $second = new AMQPMessage('{"uploadId":"two"}');
        $channel = $this->buildConsumingChannel([$first, $second]);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $handled = [];
        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processed = $queueService->consumeQueueUntilDeadline(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (array $eventData) use (&$handled): void {
                $handled[] = $eventData['uploadId'];
            },
            time() + 60
        );

        $this->assertSame(2, $processed);
        $this->assertSame(['one', 'two'], $handled);
    }

    public function testConsumeQueueUntilDeadlineRequeuesFailingMessageWithIncreasedTryCounter(): void
    {
        $message = new AMQPMessage('{"uploadId":"bad"}');
        $channel = $this->buildConsumingChannel([$message]);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $published) => '{"uploadId":"bad"}' === $published->getBody()
                && 1 === $published->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'UPLOAD_FINALIZATION'
        )->shouldBeCalledOnce();
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('try 1 of 3'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $processed = $queueService->consumeQueueUntilDeadline(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            },
            time() + 60
        );

        $this->assertSame(0, $processed);
    }

    public function testConsumeQueueUntilDeadlineDropsMessageAfterThirdFailedTryAndCallsOnDropped(): void
    {
        $message = new AMQPMessage('{"uploadId":"bad"}', ['application_headers' => new AMQPTable(['x-try-count' => 2])]);
        $channel = $this->buildConsumingChannel([$message]);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('Dropping message'))->shouldBeCalledOnce();

        $dropped = [];
        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $queueService->consumeQueueUntilDeadline(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                throw new RuntimeException('boom');
            },
            time() + 60,
            function (array $eventData) use (&$dropped): void {
                $dropped[] = $eventData;
            }
        );

        $this->assertSame([['uploadId' => 'bad']], $dropped);
    }

    public function testConsumeQueueUntilDeadlineDoesNotHandleAMessageWhichWasRedeliveredTooOften(): void
    {
        $message = new AMQPMessage('{"uploadId":"crashing"}', ['application_headers' => new AMQPTable(['x-try-count' => 2])]);
        $message->setDeliveryInfo(1, true, '', 'UPLOAD_FINALIZATION');
        $channel = $this->buildConsumingChannel([$message]);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('redelivered too often'))->shouldBeCalledOnce();

        $dropped = [];
        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $processed = $queueService->consumeQueueUntilDeadline(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                $this->fail('A message which was redelivered too often must not be handled again.');
            },
            time() + 60,
            function (array $eventData) use (&$dropped): void {
                $dropped[] = $eventData;
            }
        );

        $this->assertSame(0, $processed);
        $this->assertSame([['uploadId' => 'crashing']], $dropped);
    }

    public function testConsumeQueueUntilDeadlineHandlesARedeliveredMessageWhichStillHasTries(): void
    {
        $message = new AMQPMessage('{"uploadId":"retry"}');
        $message->setDeliveryInfo(1, true, '', 'UPLOAD_FINALIZATION');
        $channel = $this->buildConsumingChannel([$message]);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processed = $queueService->consumeQueueUntilDeadline(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, function (): void {}, time() + 60);

        $this->assertSame(1, $processed);
    }

    public function testConsumeQueueStopsWhenHandlerAsksToAndPutsMessageBackWithUnchangedTryCounter(): void
    {
        $stoppingMessage = new AMQPMessage('{"elementId":"stop"}', ['application_headers' => new AMQPTable(['x-try-count' => 1])]);
        $neverFetchedMessage = new AMQPMessage('{"elementId":"later"}');

        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('ELASTICSEARCH_REINDEX_FILE')->shouldBeCalledOnce()->willReturn($stoppingMessage, $neverFetchedMessage);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"stop"}' === $message->getBody()
                && 1 === $message->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'ELASTICSEARCH_REINDEX_FILE'
        )->shouldBeCalledOnce();
        $channel->close()->shouldBeCalledOnce();
        $stoppingMessage->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('storage down'))->shouldBeCalledOnce();
        $logger->error(Argument::cetera())->shouldNotBeCalled();

        $onDroppedCalled = false;
        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $this->assertSame(0, $queueService->consumeQueue(
            RabbitMQQueueType::ELASTICSEARCH_REINDEX_FILE_QUEUE,
            function (): void {
                throw new QueueConsumerStopException('storage down');
            },
            null,
            function () use (&$onDroppedCalled): void {
                $onDroppedCalled = true;
            }
        ));
        $this->assertFalse($onDroppedCalled);
    }

    public function testConsumeQueueUntilDeadlineStopsWhenHandlerAsksToAndPutsMessageBackWithUnchangedTryCounter(): void
    {
        $first = new AMQPMessage('{"uploadId":"stop"}', ['application_headers' => new AMQPTable(['x-try-count' => 2])]);
        $second = new AMQPMessage('{"uploadId":"later"}');
        $channel = $this->buildConsumingChannel([$first, $second]);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $published) => '{"uploadId":"stop"}' === $published->getBody()
                && 2 === $published->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'UPLOAD_FINALIZATION'
        )->shouldBeCalledOnce();
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('storage down'))->shouldBeCalledOnce();
        $logger->error(Argument::cetera())->shouldNotBeCalled();

        $onDroppedCalled = false;
        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $processed = $queueService->consumeQueueUntilDeadline(
            RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE,
            function (): void {
                throw new QueueConsumerStopException('storage down');
            },
            time() + 60,
            function () use (&$onDroppedCalled): void {
                $onDroppedCalled = true;
            }
        );

        $this->assertSame(0, $processed);
        $this->assertFalse($onDroppedCalled);
    }

    public function testConsumeQueueUntilDeadlineDoesNotWaitOnceTheDeadlineHasPassed(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_qos(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_consume(Argument::cetera())->shouldBeCalledOnce();
        $channel->is_consuming()->willReturn(true);
        $channel->wait(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $this->assertSame(0, $queueService->consumeQueueUntilDeadline(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, function (): void {}, time() - 1));
    }

    public function testConsumeQueueUntilDeadlineStopsWhenTheConsumerWasCancelled(): void
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_qos(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_consume(Argument::cetera())->shouldBeCalledOnce();
        $channel->is_consuming()->willReturn(false);
        $channel->wait(Argument::cetera())->shouldNotBeCalled();
        $channel->close()->shouldBeCalledOnce();

        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $this->assertSame(0, $queueService->consumeQueueUntilDeadline(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, function (): void {}, time() + 60));
    }

    /**
     * @param list<AMQPMessage> $messages
     *
     * @return array{0: ObjectProphecy<AMQPChannel>, 1: AMQPStreamConnection}
     */
    private function createBatchChannel(array $messages): array
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare('EMBEDDING', false, true, false, false, false, Argument::type(AMQPTable::class))->shouldBeCalledOnce();
        $channel->basic_get('EMBEDDING')->willReturn(...[...$messages, null]);
        $channel->close()->shouldBeCalledOnce();
        foreach ($messages as $message) {
            $message->setChannel($channel->reveal());
        }
        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        return [$channel, $connection->reveal()];
    }

    public function testConsumeQueueInBatchesHandsMessagesInBatchesAndAcknowledgesEach(): void
    {
        $messages = [new AMQPMessage('{"elementId":"1"}'), new AMQPMessage('{"elementId":"2"}'), new AMQPMessage('{"elementId":"3"}')];
        [$channel, $connection] = $this->createBatchChannel($messages);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(3);
        $channel->basic_publish(Argument::cetera())->shouldNotBeCalled();

        $batches = [];
        $queueService = new QueueService($connection, $this->prophesize(LoggerInterface::class)->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 2, function (array $batch) use (&$batches): array {
            $batches[] = array_column($batch, 'elementId');

            return [];
        });

        $this->assertSame(3, $processed);
        $this->assertSame([['1', '2'], ['3']], $batches);
    }

    public function testConsumeQueueInBatchesRequeuesOnlyTheFailedMessagesOfABatch(): void
    {
        $messages = [new AMQPMessage('{"elementId":"good"}'), new AMQPMessage('{"elementId":"bad"}')];
        [$channel, $connection] = $this->createBatchChannel($messages);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"bad"}' === $message->getBody()
                && 1 === $message->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'EMBEDDING'
        )->shouldBeCalledOnce();
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('try 1 of 3'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection, $logger->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 10, fn (array $batch): array => [1 => new RuntimeException('boom')]);

        $this->assertSame(1, $processed);
    }

    public function testConsumeQueueInBatchesPutsDeferredMessagesBackUnchangedAndContinues(): void
    {
        $messages = [new AMQPMessage('{"elementId":"later"}', ['application_headers' => new AMQPTable(['x-try-count' => 1])]), new AMQPMessage('{"elementId":"good"}'), new AMQPMessage('{"elementId":"next"}')];
        [$channel, $connection] = $this->createBatchChannel($messages);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(3);
        // the try count stays 1
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"later"}' === $message->getBody()
                && 1 === $message->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'EMBEDDING'
        )->shouldBeCalledOnce();
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::cetera())->shouldNotBeCalled();

        $batches = [];
        $queueService = new QueueService($connection, $logger->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 2, function (array $batch) use (&$batches): array {
            $batches[] = array_column($batch, 'elementId');

            return 'later' === $batch[0]['elementId'] ? [0 => new QueueMessageDeferredException('rate limited')] : [];
        });

        $this->assertSame(2, $processed);
        $this->assertSame([['later', 'good'], ['next']], $batches, 'the deferred message is put back at the end of the run, not consumed again');
    }

    public function testConsumeQueueInBatchesFailsTheWholeBatchIfTheHandlerThrows(): void
    {
        $messages = [new AMQPMessage('{"elementId":"1"}', ['application_headers' => new AMQPTable(['x-try-count' => 2])]), new AMQPMessage('{"elementId":"2"}')];
        [$channel, $connection] = $this->createBatchChannel($messages);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);
        // the first message is dropped after its third try, the second one is requeued
        $channel->basic_publish(Argument::that(fn (AMQPMessage $message) => '{"elementId":"2"}' === $message->getBody()), '', 'EMBEDDING')->shouldBeCalledOnce();
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::containingString('Dropping message'))->shouldBeCalledOnce();
        $logger->error(Argument::containingString('try 1 of 3'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection, $logger->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 10, function (): array {
            throw new RuntimeException('boom');
        });

        $this->assertSame(0, $processed);
    }

    public function testConsumeQueueInBatchesPutsTheBatchBackUnchangedAndStopsWhenTheHandlerAsksTo(): void
    {
        $messages = [new AMQPMessage('{"elementId":"1"}', ['application_headers' => new AMQPTable(['x-try-count' => 1])])];
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        // the second message is never fetched
        $channel->basic_get('EMBEDDING')->shouldBeCalledTimes(1)->willReturn($messages[0]);
        $channel->close()->shouldBeCalledOnce();
        $messages[0]->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();
        $channel->basic_publish(
            Argument::that(fn (AMQPMessage $message) => '{"elementId":"1"}' === $message->getBody()
                && 1 === $message->get('application_headers')->getNativeData()['x-try-count']),
            '',
            'EMBEDDING'
        )->shouldBeCalledOnce();
        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('rate limited'))->shouldBeCalledOnce();

        $queueService = new QueueService($connection->reveal(), $logger->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 1, function (): array {
            throw new QueueConsumerStopException('rate limited');
        });

        $this->assertSame(0, $processed);
    }

    public function testConsumeQueueInBatchesPassesUndecodableMessagesAsEmptyArrays(): void
    {
        $messages = [new AMQPMessage('not json'), new AMQPMessage('[1, 2]')];
        [$channel, $connection] = $this->createBatchChannel($messages);
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledTimes(2);

        $received = null;
        $queueService = new QueueService($connection, $this->prophesize(LoggerInterface::class)->reveal());
        $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 10, function (array $batch) use (&$received): array {
            $received = $batch;

            return [];
        });

        $this->assertSame([[], [1, 2]], $received);
    }

    public function testConsumeQueueInBatchesStopsAtMessagesWhichWerePublishedAfterTheRunStarted(): void
    {
        $old = new AMQPMessage('{"elementId":"old"}');
        $new = new AMQPMessage('{"elementId":"new"}', ['timestamp' => time() + 3600]);
        $channel = $this->prophesize(AMQPChannel::class);
        $channel->queue_declare(Argument::cetera())->shouldBeCalledOnce();
        $channel->basic_get('EMBEDDING')->shouldBeCalledTimes(2)->willReturn($old, $new);
        $channel->close()->shouldBeCalledOnce();
        $old->setChannel($channel->reveal());
        $new->setChannel($channel->reveal());
        $channel->basic_ack(Argument::any(), Argument::any())->shouldBeCalledOnce();
        $channel->basic_nack(Argument::any(), Argument::any(), true)->shouldBeCalledOnce();
        $connection = $this->prophesize(AMQPStreamConnection::class);
        $connection->channel()->willReturn($channel->reveal());

        $batches = [];
        $queueService = new QueueService($connection->reveal(), $this->prophesize(LoggerInterface::class)->reveal());
        $processed = $queueService->consumeQueueInBatches(RabbitMQQueueType::EMBEDDING_QUEUE, 10, function (array $batch) use (&$batches): array {
            $batches[] = array_column($batch, 'elementId');

            return [];
        });

        $this->assertSame(1, $processed);
        $this->assertSame([['old']], $batches);
    }
}
