<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\Regex;
use App\Service\CreateElementFromRawDataService;
use App\Service\ExternalId\ExternalCollectionService;
use App\Service\ExternalId\ExternalIdStore;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The element type of an external collection has to be a type which clients can create, and is fixed once the
 * collection has elements.
 */
class ExternalCollectionElementPropertyChangeEventListener
{
    public function __construct(
        private ExternalIdStore $externalIdStore,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (ExternalCollectionService::LABEL !== $event->getLabelOrType()) {
            return;
        }
        $property = ExternalCollectionService::ELEMENT_TYPE_PROPERTY;
        $changedProperties = $event->getChangedProperties();
        /** @psalm-suppress MixedAssignment */
        $elementType = array_key_exists($property, $changedProperties)
            ? $changedProperties[$property]
            : ($event->getElement()?->getProperties()[$property] ?? null);
        /** @psalm-suppress MixedAssignment */
        $previousElementType = $event->getPreviousProperties()[$property] ?? null;
        if (null !== $event->getElement() && $elementType === $previousElementType) {
            return;
        }
        if (!is_string($elementType)
            || 1 !== \Safe\preg_match(Regex::TYPE, $elementType)
            || in_array($elementType, CreateElementFromRawDataService::RESERVED_TYPES, true)
        ) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($property, 'a node label or relation type which clients can create', $elementType);
        }
        $id = $event->getElement()?->getId();
        if (null !== $id && $this->externalIdStore->hasRecords($id)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The property 'elementType' of an external collection can't be changed once it has elements.");
        }
    }
}
