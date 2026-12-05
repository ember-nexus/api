<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\QueueConsumerStopException;
use App\Exception\QueueMessageDeferredException;
use App\Type\RabbitMQQueueType;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class QueueService
{
    public const int MAX_TRIES = 3;
    private const string TRY_COUNT_HEADER = 'x-try-count';

    /**
     * Queue types declared with a bounded length + dead-letter target; opt-in per queue, since some queue types
     * (e.g. ones drained promptly by a cron job) never grow large enough to need a bound.
     *
     * @var RabbitMQQueueType[]
     */
    private const array BOUNDED_LENGTH_QUEUE_TYPES = [
        RabbitMQQueueType::ELASTICSEARCH_UPDATE_OWNERSHIP_QUEUE,
    ];

    private const int MAX_QUEUE_LENGTH = 100_000;

    public function __construct(
        private AMQPStreamConnection $amqpStreamConnection,
        private LoggerInterface $logger,
    ) {
    }

    public function publishEvent(RabbitMQQueueType $queueType, mixed $eventData): void
    {
        $channel = $this->amqpStreamConnection->channel();
        $queue = $queueType->value;
        $channel = $this->declareQueue($channel, $queueType);
        $jsonMessage = \Safe\json_encode($eventData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $properties = [
            'timestamp' => time(),
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ];
        $message = new AMQPMessage($jsonMessage, $properties);
        $channel->basic_publish($message, '', $queue);
        $channel->close();
    }

    /**
     * Drains messages currently waiting in the given queue, calling $handler for each. A failed (or undecodable)
     * message is logged and republished at the end of the queue with an incremented try counter, up to MAX_TRIES,
     * after which it is dropped instead.
     *
     * Consumption stops, leaving the message untouched, as soon as a message published after this call started is
     * reached: the queue is strictly FIFO, so that message belongs to a later run's backlog. $deadline is checked
     * before each fetch for the same reason.
     *
     * Returns the number of successfully processed messages.
     *
     * $onDropped is called with the event data of a message which is dropped after its last failed try. A handler
     * which throws {@see QueueConsumerStopException} stops the consumption; its message is put back as it was.
     *
     * @param callable(array<string, mixed>): void        $handler
     * @param (callable(array<string, mixed>): void)|null $onDropped
     */
    public function consumeQueue(RabbitMQQueueType $queueType, callable $handler, ?int $deadline = null, ?callable $onDropped = null): int
    {
        $channel = $this->amqpStreamConnection->channel();
        $queue = $queueType->value;
        $channel = $this->declareQueue($channel, $queueType);

        $runStart = time();
        $processedMessages = 0;
        /** @var array<array{body: string, tries: int}> $messagesToRequeue */
        $messagesToRequeue = [];
        while (null === $deadline || time() < $deadline) {
            $message = $channel->basic_get($queue);
            if (null === $message) {
                break;
            }
            if ($this->getMessageTimestamp($message) > $runStart) {
                // reached a message published after this run started: the backlog from before this run has been
                // fully drained (by this instance, or by concurrently running ones), give it back untouched
                $message->nack(true);
                break;
            }
            try {
                /** @var array<string, mixed> $eventData */
                $eventData = \Safe\json_decode($message->getBody(), true);
                $handler($eventData);
                ++$processedMessages;
            } catch (QueueConsumerStopException $stopException) {
                $this->logger->warning(sprintf("Stopping consumption of queue '%s': %s", $queue, $stopException->getMessage()));
                $messagesToRequeue[] = ['body' => $message->getBody(), 'tries' => $this->getTryCount($message)];
                $message->ack();

                break;
            } catch (Throwable $throwable) {
                $tries = $this->getTryCount($message) + 1;
                if ($tries >= self::MAX_TRIES) {
                    $this->logger->error(sprintf(
                        "Dropping message of queue '%s' after %d failed tries: %s. Message body: %s",
                        $queue,
                        $tries,
                        $throwable->getMessage(),
                        $message->getBody()
                    ));
                    $this->callOnDropped($onDropped, $message);
                } else {
                    $this->logger->error(sprintf(
                        "Failed to process message of queue '%s' (try %d of %d), requeueing it: %s. Message body: %s",
                        $queue,
                        $tries,
                        self::MAX_TRIES,
                        $throwable->getMessage(),
                        $message->getBody()
                    ));
                    $messagesToRequeue[] = ['body' => $message->getBody(), 'tries' => $tries];
                }
            }
            $message->ack();
        }

        foreach ($messagesToRequeue as $messageToRequeue) {
            $properties = [
                'application_headers' => new AMQPTable([self::TRY_COUNT_HEADER => $messageToRequeue['tries']]),
                // a fresh timestamp on every retry republish is intentional, not an oversight: it only means this
                // message becomes eligible for a later run's backlog-cutoff, never the one currently in progress
                'timestamp' => time(),
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            ];
            $channel->basic_publish(new AMQPMessage($messageToRequeue['body'], $properties), '', $queue);
        }

        $channel->close();

        return $processedMessages;
    }

    /**
     * Like {@see self::consumeQueue()}, but hands up to $batchSize messages at once to $handler, e.g. to send them to an
     * external API in one request. The handler returns the failures of the batch, by the index of the message in the
     * batch; failed messages are retried or dropped like in {@see self::consumeQueue()}. Messages whose failure is a
     * {@see QueueMessageDeferredException} are put back unchanged at the end of the run, without counting a try. A
     * handler which throws fails the whole batch, a handler which throws {@see QueueConsumerStopException} puts the
     * whole batch back as it was and stops the consumption. Undecodable messages are passed as empty arrays, the handler
     * decides about them.
     *
     * Returns the number of successfully processed messages.
     *
     * @param callable(list<array<string, mixed>>): array<int, Throwable> $handler
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function consumeQueueInBatches(RabbitMQQueueType $queueType, int $batchSize, callable $handler, ?int $deadline = null): int
    {
        $channel = $this->amqpStreamConnection->channel();
        $queue = $queueType->value;
        $channel = $this->declareQueue($channel, $queueType);

        $runStart = time();
        $processedMessages = 0;
        /** @var array<array{body: string, tries: int}> $messagesToRequeue */
        $messagesToRequeue = [];
        $reachedEnd = false;
        while (!$reachedEnd && (null === $deadline || time() < $deadline)) {
            /** @var list<AMQPMessage> $messages */
            $messages = [];
            /** @var list<array<string, mixed>> $batch */
            $batch = [];
            $maxMessages = max(1, $batchSize);
            for ($fetched = 0; $fetched < $maxMessages; ++$fetched) {
                $message = $channel->basic_get($queue);
                if (null === $message) {
                    $reachedEnd = true;
                    break;
                }
                if ($this->getMessageTimestamp($message) > $runStart) {
                    // see consumeQueue(): the message belongs to the backlog of a later run
                    $message->nack(true);
                    $reachedEnd = true;
                    break;
                }
                $messages[] = $message;
                try {
                    $batch[] = $this->decodeEventData($message->getBody());
                } catch (Throwable) {
                    $batch[] = [];
                }
            }
            if ([] === $messages) {
                break;
            }

            try {
                $failures = $handler($batch);
            } catch (QueueConsumerStopException $stopException) {
                $this->logger->warning(sprintf("Stopping consumption of queue '%s': %s", $queue, $stopException->getMessage()));
                foreach ($messages as $message) {
                    $messagesToRequeue[] = ['body' => $message->getBody(), 'tries' => $this->getTryCount($message)];
                    $message->ack();
                }
                break;
            } catch (Throwable $throwable) {
                $failures = array_fill(0, count($messages), $throwable);
            }

            foreach ($messages as $index => $message) {
                $failure = $failures[$index] ?? null;
                if (null === $failure) {
                    ++$processedMessages;
                } elseif ($failure instanceof QueueMessageDeferredException) {
                    $messagesToRequeue[] = ['body' => $message->getBody(), 'tries' => $this->getTryCount($message)];
                } else {
                    $tries = $this->getTryCount($message) + 1;
                    if ($tries >= self::MAX_TRIES) {
                        $this->logger->error(sprintf(
                            "Dropping message of queue '%s' after %d failed tries: %s. Message body: %s",
                            $queue,
                            $tries,
                            $failure->getMessage(),
                            $message->getBody()
                        ));
                    } else {
                        $this->logger->error(sprintf(
                            "Failed to process message of queue '%s' (try %d of %d), requeueing it: %s. Message body: %s",
                            $queue,
                            $tries,
                            self::MAX_TRIES,
                            $failure->getMessage(),
                            $message->getBody()
                        ));
                        $messagesToRequeue[] = ['body' => $message->getBody(), 'tries' => $tries];
                    }
                }
                $message->ack();
            }
        }

        foreach ($messagesToRequeue as $messageToRequeue) {
            $properties = [
                'application_headers' => new AMQPTable([self::TRY_COUNT_HEADER => $messageToRequeue['tries']]),
                'timestamp' => time(),
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            ];
            $channel->basic_publish(new AMQPMessage($messageToRequeue['body'], $properties), '', $queue);
        }

        $channel->close();

        return $processedMessages;
    }

    /**
     * @return array<string, mixed> empty if the body is no JSON object
     */
    private function decodeEventData(string $body): array
    {
        /** @psalm-suppress MixedAssignment */
        $eventData = \Safe\json_decode($body, true);
        if (!is_array($eventData)) {
            return [];
        }
        /** @var array<string, mixed> $eventData */

        return $eventData;
    }

    /**
     * Blocks and processes messages as soon as they arrive, until $deadline is reached; nothing is polled. Meant for
     * queues whose messages should be handled without waiting for the next scheduled run, as the job is restarted
     * by the scheduler after it ended. Messages are fetched one at a time and acknowledged after they were handled, so
     * a crashed worker does not lose its message: it is redelivered, which counts as a failed try.
     *
     * Failed messages are handled like in {@see self::consumeQueue()}: republished with an incremented try counter, up to
     * MAX_TRIES, after which they are dropped and $onDropped is called.
     *
     * Returns the number of successfully processed messages.
     *
     * @param callable(array<string, mixed>): void        $handler
     * @param (callable(array<string, mixed>): void)|null $onDropped
     */
    public function consumeQueueUntilDeadline(RabbitMQQueueType $queueType, callable $handler, int $deadline, ?callable $onDropped = null): int
    {
        $channel = $this->amqpStreamConnection->channel();
        $queue = $queueType->value;
        $channel = $this->declareQueue($channel, $queueType);
        $channel->basic_qos(0, 1, false);

        $processedMessages = 0;
        $shouldStop = false;
        $channel->basic_consume($queue, '', false, false, false, false, function (AMQPMessage $message) use ($channel, $queue, $handler, $onDropped, &$processedMessages, &$shouldStop): void {
            $tries = $this->getTryCount($message) + ($message->isRedelivered() ? 1 : 0);
            try {
                if ($tries >= self::MAX_TRIES) {
                    // already failed (e.g. crashed the worker) too often, handling it again is not safe
                    throw new RuntimeException('The message was redelivered too often.');
                }
                /** @var array<string, mixed> $eventData */
                $eventData = \Safe\json_decode($message->getBody(), true);
                $handler($eventData);
                ++$processedMessages;
            } catch (QueueConsumerStopException $stopException) {
                $this->logger->warning(sprintf("Stopping consumption of queue '%s': %s", $queue, $stopException->getMessage()));
                $shouldStop = true;
                // not the message's fault, so it is put back with the try counter it arrived with
                $properties = [
                    'application_headers' => new AMQPTable([self::TRY_COUNT_HEADER => $this->getTryCount($message)]),
                    'timestamp' => time(),
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                ];
                $channel->basic_publish(new AMQPMessage($message->getBody(), $properties), '', $queue);
            } catch (Throwable $throwable) {
                ++$tries;
                if ($tries >= self::MAX_TRIES) {
                    $this->logger->error(sprintf(
                        "Dropping message of queue '%s' after %d failed tries: %s. Message body: %s",
                        $queue,
                        $tries,
                        $throwable->getMessage(),
                        $message->getBody()
                    ));
                    $this->callOnDropped($onDropped, $message);
                } else {
                    $this->logger->error(sprintf(
                        "Failed to process message of queue '%s' (try %d of %d), requeueing it: %s. Message body: %s",
                        $queue,
                        $tries,
                        self::MAX_TRIES,
                        $throwable->getMessage(),
                        $message->getBody()
                    ));
                    $properties = [
                        'application_headers' => new AMQPTable([self::TRY_COUNT_HEADER => $tries]),
                        'timestamp' => time(),
                        'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    ];
                    $channel->basic_publish(new AMQPMessage($message->getBody(), $properties), '', $queue);
                }
            }
            $message->ack();
        });

        while ($channel->is_consuming() && !$shouldStop) {
            $remainingSeconds = $deadline - time();
            if ($remainingSeconds <= 0) {
                break;
            }
            try {
                $channel->wait(null, false, $remainingSeconds);
            } catch (AMQPTimeoutException) {
                break;
            }
        }
        $channel->close();

        return $processedMessages;
    }

    /**
     * @param (callable(array<string, mixed>): void)|null $onDropped
     */
    private function callOnDropped(?callable $onDropped, AMQPMessage $message): void
    {
        if (null === $onDropped) {
            return;
        }
        try {
            /** @var array<string, mixed> $eventData */
            $eventData = \Safe\json_decode($message->getBody(), true);
            $onDropped($eventData);
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf('Failed to handle dropped message of queue: %s. Message body: %s', $throwable->getMessage(), $message->getBody()));
        }
    }

    private function getTryCount(AMQPMessage $message): int
    {
        if (!$message->has('application_headers')) {
            return 0;
        }
        $headers = $message->get('application_headers');
        if (!($headers instanceof AMQPTable)) {
            return 0;
        }
        $nativeData = $headers->getNativeData();

        return isset($nativeData[self::TRY_COUNT_HEADER]) && is_int($nativeData[self::TRY_COUNT_HEADER]) ? $nativeData[self::TRY_COUNT_HEADER] : 0;
    }

    /**
     * Missing timestamp (e.g. a message published before this property existed) is treated as old enough to
     * process, not as "just published" - the safe default, and self-resolving once queues are recreated.
     */
    private function getMessageTimestamp(AMQPMessage $message): int
    {
        if (!$message->has('timestamp')) {
            return 0;
        }
        /** @psalm-suppress MixedAssignment */
        $timestamp = $message->get('timestamp');

        return is_int($timestamp) ? $timestamp : 0;
    }

    private function hasBoundedLength(RabbitMQQueueType $queueType): bool
    {
        return in_array($queueType, self::BOUNDED_LENGTH_QUEUE_TYPES, true);
    }

    /**
     * Declares the given queue as durable, adding a bounded length + dead-letter target for queue types opted
     * into that via {@see self::BOUNDED_LENGTH_QUEUE_TYPES}.
     *
     * If a queue of the same name was already declared elsewhere with different arguments, RabbitMQ refuses the
     * redeclaration with a 406 PRECONDITION_FAILED error, which also closes the channel; in that case it is dropped
     * and recreated with the new arguments on a fresh channel.
     */
    private function declareQueue(AMQPChannel $channel, RabbitMQQueueType $queueType): AMQPChannel
    {
        $queue = $queueType->value;
        if (!$this->hasBoundedLength($queueType)) {
            try {
                $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([]));

                return $channel;
            } catch (AMQPProtocolChannelException $exception) {
                if (406 !== $exception->amqp_reply_code) {
                    throw $exception;
                }
                $this->logger->warning(sprintf(
                    "Queue '%s' already existed with different arguments; deleting and redeclaring it with the current arguments.",
                    $queue
                ));
                $freshChannel = $this->amqpStreamConnection->channel();
                $freshChannel->queue_delete($queue);
                $freshChannel->queue_declare($queue, false, true, false, false, false, new AMQPTable([]));

                return $freshChannel;
            }
        }

        $deadLetterQueue = $queue.'.dead-letter';
        $arguments = new AMQPTable([
            'x-max-length' => self::MAX_QUEUE_LENGTH,
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $deadLetterQueue,
        ]);

        try {
            $channel->queue_declare($deadLetterQueue, false, true, false, false, false, new AMQPTable(['x-max-length' => self::MAX_QUEUE_LENGTH]));
            $channel->queue_declare($queue, false, true, false, false, false, $arguments);

            return $channel;
        } catch (AMQPProtocolChannelException $exception) {
            if (406 !== $exception->amqp_reply_code) {
                throw $exception;
            }
            $this->logger->warning(sprintf(
                "Queue '%s' or its dead-letter queue already existed with different arguments; deleting and redeclaring both with the current arguments.",
                $queue
            ));
            $freshChannel = $this->amqpStreamConnection->channel();
            $freshChannel->queue_delete($deadLetterQueue);
            $freshChannel->queue_delete($queue);
            $freshChannel->queue_declare($deadLetterQueue, false, true, false, false, false, new AMQPTable(['x-max-length' => self::MAX_QUEUE_LENGTH]));
            $freshChannel->queue_declare($queue, false, true, false, false, false, $arguments);

            return $freshChannel;
        }
    }
}
