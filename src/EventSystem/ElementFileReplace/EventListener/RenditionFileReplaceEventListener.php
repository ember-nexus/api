<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFileReplace\EventListener;

use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Service\Rendition\RenditionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Throwable;

/**
 * A replaced file invalidates the renditions which were made from the previous one: every rendition whose source hash
 * differs from the hash of the new file is deleted (all of them, if the new file has no hash). Renditions of an
 * identical file, e.g. after a rename which only changes the extension, stay.
 *
 * A failing cleanup does not fail the request, the stale renditions are found by `rendition:check`.
 *
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
class RenditionFileReplaceEventListener
{
    public function __construct(
        private RenditionService $renditionService,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onElementFileReplaceEvent(ElementFileReplaceEvent $event): void
    {
        try {
            $this->renditionService->deleteRenditions(
                $event->getElementId(),
                fn (string $name, array $metadata, ?string $sourceHash): bool => $this->renditionService->isStale($metadata, $sourceHash)
            );
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to delete the stale renditions of a replaced file.', ['elementId' => $event->getElementId()->toString(), 'exception' => $throwable]);
        }
    }
}
