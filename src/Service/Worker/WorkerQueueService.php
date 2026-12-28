<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\Worker\WorkerQueueMessage;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use Monolog\Attribute\WithMonologChannel;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The RabbitMQ side of workers: job queues per worker and priority (quorum queues, FIFO, durable), the dead letter
 * queue of each worker, and the global queues for reminders.
 *
 * Publishing is the frequent operation and takes one round trip: the channel is reused and queues are not declared in
 * advance. Messages are published as `mandatory`, so RabbitMQ returns those for which there is no queue; the queue is
 * declared then and the message published again. This also covers queues which another process deleted.
 */
#[WithMonologChannel('worker')]
class WorkerQueueService
{
    public const string JOB_TIMEOUT_QUEUE = 'ember-nexus.job-timeout';
    public const string JOB_TIMEOUT_EXPIRED_QUEUE = 'ember-nexus.job-timeout.expired';
    public const int CONFIRM_TIMEOUT_IN_SECONDS = 10;

    private ?AMQPChannel $publishChannel = null;
    private bool $rejected = false;
    private bool $returned = false;

    public function __construct(
        private AMQPStreamConnection $amqpStreamConnection,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private LoggerInterface $logger,
    ) {
    }

    public static function getJobQueueName(string $workerId, string $priority): string
    {
        return sprintf('ember-nexus.worker.%s.%s', $workerId, $priority);
    }

    public static function getDeadQueueName(string $workerId): string
    {
        return sprintf('ember-nexus.worker.%s.dead', $workerId);
    }

    /**
     * @param array<string, mixed> $message
     */
    public function publishJob(string $workerId, string $priority, array $message): void
    {
        $this->publish(self::getJobQueueName($workerId, $priority), $message);
    }

    /**
     * @param array<string, mixed> $message
     */
    public function publishDead(string $workerId, array $message): void
    {
        $this->publish(self::getDeadQueueName($workerId), $message);
    }

    /**
     * The reminder `{jobId, attempt}`, which comes back through the queue of expired reminders after the check
     * interval.
     */
    public function publishReminder(string $jobId, int $attempt): void
    {
        $this->publish(self::JOB_TIMEOUT_QUEUE, ['jobId' => $jobId, 'attempt' => $attempt]);
    }

    /**
     * Fetches the oldest message, null if the queue is empty. The message has to be acknowledged or requeued.
     */
    public function get(string $queue): ?WorkerQueueMessage
    {
        $channel = $this->amqpStreamConnection->channel();
        try {
            $message = $channel->basic_get($queue, false);
        } catch (AMQPProtocolChannelException $exception) { // @phpstan-ignore catch.neverThrown (the broker closes the channel)
            if (404 !== $exception->amqp_reply_code) {
                throw $exception;
            }

            return null; // nothing was published to the queue yet; the broker closed the channel
        }
        if (!$message instanceof AMQPMessage) {
            $channel->close();

            return null;
        }
        $decoded = \Safe\json_decode($message->getBody(), true);
        if (!is_array($decoded)) {
            $this->logger->error('A message of a worker queue is not valid JSON and is dropped.', ['queue' => $queue]);
            $channel->basic_ack($message->getDeliveryTag());
            $channel->close();

            return $this->get($queue);
        }

        /** @var array<string, mixed> $decoded */
        return new WorkerQueueMessage($channel, $message, $decoded);
    }

    /**
     * The number of messages which wait in the queue, 0 for queues which do not exist. Approximate.
     */
    public function count(string $queue): int
    {
        $channel = $this->amqpStreamConnection->channel();
        try {
            $result = $channel->queue_declare($queue, true);

            return is_array($result) && is_int($result[1] ?? null) ? $result[1] : 0;
        } catch (AMQPProtocolChannelException) {
            return 0; // the broker closes the channel for missing queues
        } finally {
            try {
                $channel->close();
            } catch (Throwable) {
                // closed by the broker already
            }
        }
    }

    /**
     * The messages of the queues of all priorities of the worker, by priority.
     *
     * @return array<string, int>
     */
    public function countJobs(string $workerId): array
    {
        $counts = [];
        foreach (WorkersConfiguration::PRIORITIES as $priority) {
            $counts[$priority] = $this->count(self::getJobQueueName($workerId, $priority));
        }

        return $counts;
    }

    public function deleteWorkerQueues(string $workerId): void
    {
        $channel = $this->amqpStreamConnection->channel();
        foreach ([...array_map(static fn (string $priority): string => self::getJobQueueName($workerId, $priority), WorkersConfiguration::PRIORITIES), self::getDeadQueueName($workerId)] as $queue) {
            try {
                $channel->queue_delete($queue);
            } catch (Throwable $throwable) {
                $this->logger->warning(sprintf("The queue '%s' of a deleted worker could not be deleted.", $queue), ['exception' => $throwable->getMessage()]);

                return;
            }
        }
        $channel->close();
    }

    /**
     * @param array<string, mixed> $message
     *
     * @throws RuntimeException if the broker did not take the message over
     */
    private function publish(string $queue, array $message): void
    {
        $amqpMessage = new AMQPMessage(
            \Safe\json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT, 'timestamp' => time()]
        );
        if ($this->send($queue, $amqpMessage)) {
            return;
        }
        $this->declareQueue($queue);
        if (!$this->send($queue, $amqpMessage)) {
            throw new RuntimeException(sprintf("RabbitMQ has no queue '%s' for a message.", $queue));
        }
    }

    /**
     * @return bool false if there is no such queue
     *
     * @throws RuntimeException if the broker rejected the message
     */
    private function send(string $queue, AMQPMessage $message): bool
    {
        $channel = $this->getPublishChannel();
        $this->rejected = false;
        $this->returned = false;
        try {
            $channel->basic_publish($message, '', $queue, true);
            // a returned message arrives before its confirm
            $channel->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT_IN_SECONDS);
        } catch (Throwable $throwable) {
            $this->publishChannel = null; // unknown state, the next message gets a new channel
            throw $throwable;
        }
        /** @psalm-suppress TypeDoesNotContainType set by the handler */
        if ($this->rejected) { // @phpstan-ignore if.alwaysFalse (set by the handler)
            throw new RuntimeException(sprintf("RabbitMQ rejected a message for the queue '%s'.", $queue));
        }

        /** @psalm-suppress TypeDoesNotContainType set by the listener */
        return !$this->returned; // @phpstan-ignore booleanNot.alwaysTrue (set by the listener)
    }

    /**
     * The channel for publishing, with confirms. It is opened again if it or its connection was closed.
     */
    private function getPublishChannel(): AMQPChannel
    {
        if (null !== $this->publishChannel && $this->publishChannel->is_open()) {
            return $this->publishChannel;
        }
        $channel = $this->amqpStreamConnection->channel();
        $channel->confirm_select();
        $channel->set_nack_handler(function (): void {
            $this->rejected = true;
        });
        $channel->set_return_listener(function (): void {
            $this->returned = true;
        });

        return $this->publishChannel = $channel;
    }

    private function declareQueue(string $queue): void
    {
        // the queue of expired reminders first: reminders which expire without it are dropped
        if (self::JOB_TIMEOUT_QUEUE === $queue) {
            $this->declareQueue(self::JOB_TIMEOUT_EXPIRED_QUEUE);
        }
        $channel = $this->amqpStreamConnection->channel();
        try {
            $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable($this->getArguments($queue)));
        } catch (AMQPProtocolChannelException $exception) {
            if (406 !== $exception->amqp_reply_code) {
                throw $exception;
            }
            // another process created the queue with other arguments in the meantime, it is used as it is
            $this->logger->warning(sprintf("The queue '%s' exists with other arguments than the configured ones, it is used as it is.", $queue));
        }
        try {
            $channel->close();
        } catch (Throwable) {
            // closed by the broker already
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getArguments(string $queue): array
    {
        if (self::JOB_TIMEOUT_QUEUE === $queue) {
            return [
                'x-message-ttl' => $this->emberNexusConfiguration->getWorkers()->timeoutCheckIntervalInSeconds * 1000,
                'x-dead-letter-exchange' => '',
                'x-dead-letter-routing-key' => self::JOB_TIMEOUT_EXPIRED_QUEUE,
            ];
        }
        if (self::JOB_TIMEOUT_EXPIRED_QUEUE === $queue) {
            return [];
        }

        return ['x-queue-type' => 'quorum'];
    }
}
