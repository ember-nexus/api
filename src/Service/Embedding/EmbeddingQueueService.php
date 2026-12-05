<?php

declare(strict_types=1);

namespace App\Service\Embedding;

use App\Service\QueueService;
use App\Type\RabbitMQQueueType;
use App\Type\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects the elements whose embeddings have to be calculated (again) while a request validates its writes, and
 * announces them in the queue `EMBEDDING` once they were written. Elements whose write fails are never announced.
 */
class EmbeddingQueueService implements ResetInterface
{
    /**
     * @var array<string, true> ids of elements, as keys
     */
    private array $pendingElementIds = [];

    public function __construct(
        private QueueService $queueService,
    ) {
    }

    public function markForCalculation(Uuid $elementId): void
    {
        $this->pendingElementIds[$elementId->toString()] = true;
    }

    public function isMarkedForCalculation(Uuid $elementId): bool
    {
        return array_key_exists($elementId->toString(), $this->pendingElementIds);
    }

    /**
     * Announces the element, if it was marked before.
     */
    public function publishIfMarked(?Uuid $elementId): void
    {
        if (null === $elementId || !$this->isMarkedForCalculation($elementId)) {
            return;
        }
        unset($this->pendingElementIds[$elementId->toString()]);
        $this->publish($elementId);
    }

    public function publish(Uuid $elementId): void
    {
        $this->queueService->publishEvent(RabbitMQQueueType::EMBEDDING_QUEUE, ['elementId' => $elementId->toString()]);
    }

    public function reset(): void
    {
        $this->pendingElementIds = [];
    }
}
