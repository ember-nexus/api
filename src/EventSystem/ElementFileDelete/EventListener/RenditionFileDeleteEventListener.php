<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFileDelete\EventListener;

use App\EventSystem\ElementFileDelete\Event\ElementFileDeleteEvent;
use App\Service\Rendition\RenditionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Throwable;

/**
 * Without its file an element has no renditions: the metadata is removed first, then the objects.
 *
 * A failing cleanup does not fail the request, the leftovers are found by `rendition:check`.
 */
class RenditionFileDeleteEventListener
{
    public function __construct(
        private RenditionService $renditionService,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onElementFileDeleteEvent(ElementFileDeleteEvent $event): void
    {
        try {
            $this->renditionService->deleteRenditions($event->getElementId(), static fn (): bool => true);
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to delete the renditions of a removed file.', ['elementId' => $event->getElementId()->toString(), 'exception' => $throwable]);
        }
    }
}
