<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReturn\EventListener;

use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\Service\Rendition\RenditionService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The metadata of renditions is not part of the element, clients read it with `GET /<id>/rendition`.
 */
class RenditionsElementPropertyReturnEventListener
{
    #[AsEventListener]
    public function onElementPropertyReturnEvent(ElementPropertyReturnEvent $event): void
    {
        $event->addBlockedProperty(RenditionService::PROPERTY);
    }
}
