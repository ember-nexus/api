<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReturn\EventListener;

use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Responses contain the external id next to the id of the element, not inside of `data`.
 */
class ExternalIdElementPropertyReturnEventListener
{
    #[AsEventListener]
    public function onElementPropertyReturnEvent(ElementPropertyReturnEvent $event): void
    {
        $event->addBlockedProperty(ExternalIdPropertyHelper::PROPERTY);
    }
}
