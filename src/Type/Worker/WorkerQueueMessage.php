<?php

declare(strict_types=1);

namespace App\Type\Worker;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * A message which was fetched from a queue and is not acknowledged yet.
 */
final class WorkerQueueMessage
{
    private bool $settled = false;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly AMQPMessage $message,
        public readonly array $data,
    ) {
    }

    public function ack(): void
    {
        if ($this->settled) {
            return;
        }
        $this->settled = true;
        $this->channel->basic_ack($this->message->getDeliveryTag());
        $this->channel->close();
    }

    /**
     * Puts the message back, at the place where it was.
     */
    public function requeue(): void
    {
        if ($this->settled) {
            return;
        }
        $this->settled = true;
        $this->channel->basic_nack($this->message->getDeliveryTag(), false, true);
        $this->channel->close();
    }
}
