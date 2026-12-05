<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\Service\Embedding\EmbeddingQueueService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Announces elements whose embeddings have to be calculated, after they were written; see
 * {@see \App\EventSystem\ElementPropertyChange\EventListener\EmbeddingElementPropertyChangeEventListener}.
 */
class EmbeddingQueueEventListener
{
    public function __construct(
        private EmbeddingQueueService $embeddingQueueService,
    ) {
    }

    #[AsEventListener]
    public function onElementPostCreate(ElementPostCreateEvent $event): void
    {
        $this->embeddingQueueService->publishIfMarked($event->getElement()->getId());
    }

    #[AsEventListener]
    public function onElementPostMerge(ElementPostMergeEvent $event): void
    {
        $this->embeddingQueueService->publishIfMarked($event->getElement()->getId());
    }
}
