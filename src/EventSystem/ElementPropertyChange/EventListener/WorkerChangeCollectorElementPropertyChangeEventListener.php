<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Service\Worker\WorkerChangeCollector;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Hands the changes of a write to the collector of lifecycle events, after all other listeners had their say.
 */
class WorkerChangeCollectorElementPropertyChangeEventListener
{
    public function __construct(
        private WorkerChangeCollector $workerChangeCollector,
    ) {
    }

    #[AsEventListener(priority: -100)]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        $elementId = $event->getElementId();
        if (null === $elementId) {
            return;
        }
        $this->workerChangeCollector->record($elementId, $event->getChangedProperties(), null === $event->getElement() ? null : $event->getPreviousProperties());
    }
}
