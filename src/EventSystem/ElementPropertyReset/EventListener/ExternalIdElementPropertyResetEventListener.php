<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReset\EventListener;

use App\EventSystem\ElementPropertyReset\Event\ElementPropertyResetEvent;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The external id is set when an element is created and never changes, `PUT` keeps it.
 */
class ExternalIdElementPropertyResetEventListener
{
    #[AsEventListener]
    public function onElementPropertyResetEvent(ElementPropertyResetEvent $event): void
    {
        $event->addPropertyNameToBeKept(ExternalIdPropertyHelper::PROPERTY);
    }
}
