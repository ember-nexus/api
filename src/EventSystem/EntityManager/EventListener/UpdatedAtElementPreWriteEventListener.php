<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementPreCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPreMergeEvent;
use App\Service\AppStateService;
use App\Service\OriginalTimestampWriteService;
use App\Type\AppStateType;
use Safe\DateTime;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class UpdatedAtElementPreWriteEventListener
{
    public function __construct(
        private AppStateService $appStateService,
        private OriginalTimestampWriteService $originalTimestampWriteService,
    ) {
    }

    #[AsEventListener]
    public function onElementPreCreateEvent(ElementPreCreateEvent $event): void
    {
        $this->handleEvent($event);
    }

    #[AsEventListener]
    public function onElementPreMergeEvent(ElementPreMergeEvent $event): void
    {
        $this->handleEvent($event);
    }

    private function handleEvent(ElementPreCreateEvent|ElementPreMergeEvent $event): void
    {
        $element = $event->getElement();
        $keepsStoredValue = AppStateType::LOADING_BACKUP === $this->appStateService->getAppState()
            || ($event instanceof ElementPreCreateEvent && $this->originalTimestampWriteService->isActive());
        if ($keepsStoredValue && $element->hasProperty('updatedAt')) {
            return;
        }
        $element->addProperty('updatedAt', new DateTime());
    }
}
