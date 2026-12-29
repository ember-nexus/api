<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use App\Service\ExternalId\ExternalIdStore;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Removes the mappings of deleted elements. Mappings which are missed, e.g. of relations which are deleted together
 * with their node, do no harm: they are replaced once an element with their external id is created again.
 */
class ExternalIdCleanupEventListener
{
    public function __construct(
        private ExternalIdStore $externalIdStore,
    ) {
    }

    #[AsEventListener]
    public function onElementsFlushed(ElementsFlushedEvent $event): void
    {
        $elementIds = [];
        foreach ($event->getDeleted() as $element) {
            $externalId = ExternalIdPropertyHelper::get($element);
            if (null !== $externalId) {
                $elementIds[$externalId->toString()] = (string) $element->getId()?->toString();
            }
        }
        $this->externalIdStore->delete($elementIds);
    }
}
