<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReset\EventListener;

use App\EventSystem\ElementPropertyReset\Event\ElementPropertyResetEvent;
use App\Service\Rendition\RenditionService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * PUT must not remove the renditions of an element: it does not touch the file either, so they stay valid.
 */
class RenditionsElementPropertyResetEventListener
{
    #[AsEventListener]
    public function onElementPropertyResetEvent(ElementPropertyResetEvent $event): void
    {
        $event->addPropertyNameToBeKept(RenditionService::PROPERTY);
    }
}
