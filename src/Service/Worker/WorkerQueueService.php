<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\Worker\WorkerQueueMessage;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The RabbitMQ side of workers: job queues per worker and priority (quorum queues, FIFO, durable), the dead letter
 * queue of each worker, and the global queues for reminders. Publishing waits for the confirm of the broker.
 */
class WorkerQueueService
{
    public const string JOB_TIMEOUT_QUEUE = 'ember-nexus.job-timeout';
    public const string JOB_TIMEOUT_EXPIRED_QUEUE = 'ember-nexus.job-timeout.expired';
    public const int CONFIRM_TIMEOUT_IN_SECONDS = 10;

    /** @var array<string, true> */
    private array $declared = [];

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
        $this->publish(self::getJobQueueName($workerId, $priority), $message, true);
    }

    /**
     * @param array<string, mixed> $message
     */
    public function publishDead(string $workerId, array $message): void
    {
        $this->publish(self::getDeadQueueName($workerId), $message, true);
    }

    /**
     * The reminder `{jobId, attempt}`, which comes back through the queue of expired reminders after the check
     * interval.
     */
    public function publishReminder(string $jobId, int $attempt): void
    {
        $this->publish(self::JOB_TIMEOUT_QUEUE, ['jobId' => $jobId, 'attempt' => $attempt], false);
    }

    /**
     * Fetches the oldest message, null if the queue is empty. The message has to be acknowledged or requeued.
     */
    public function get(string $queue): ?WorkerQueueMessage
    {
        $this->declareQueue($queue);
        $channel = $this->amqpStreamConnection->channel();
        $message = $channel->basic_get($queue, false);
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
            } catch (Throwable) {
                return;
            }
        }
        $channel->close();
    }

    /**
     * @param array<string, mixed> $message
     */
    private function publish(string $queue, array $message, bool $confirm): void
    {
        $this->declareQueue($queue);
        $channel = $this->amqpStreamConnection->channel();
        if ($confirm) {
            $channel->confirm_select();
        }
        $channel->basic_publish(new AMQPMessage(
            \Safe\json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT, 'timestamp' => time()]
        ), '', $queue);
        if ($confirm) {
            $channel->wait_for_pending_acks(self::CONFIRM_TIMEOUT_IN_SECONDS);
        }
        $channel->close();
    }

    private function declareQueue(string $queue): void
    {
        if (isset($this->declared[$queue])) {
            return;
        }
        $channel = $this->amqpStreamConnection->channel();
        try {
            $arguments = $this->getArguments($queue);
            $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable($arguments));
            if (self::JOB_TIMEOUT_QUEUE === $queue) {
                $channel->queue_declare(self::JOB_TIMEOUT_EXPIRED_QUEUE, false, true, false, false, false, new AMQPTable([]));
            }
        } catch (AMQPProtocolChannelException $exception) {
            if (406 !== $exception->amqp_reply_code) {
                throw $exception;
            }
            // the queue exists with other arguments, e.g. after the check interval was changed; its messages are
            // worth more than the new arguments, so the existing queue is used as it is
            $this->logger->warning(sprintf("The queue '%s' exists with other arguments than the configured ones, it is used as it is.", $queue));
        }
        $this->declared[$queue] = true;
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
