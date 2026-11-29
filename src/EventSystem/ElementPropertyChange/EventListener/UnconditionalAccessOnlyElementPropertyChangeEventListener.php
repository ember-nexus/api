<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * `HAS_SEARCH_ACCESS` and `HAS_GOVERN_ACCESS` can not carry conditions.
 *
 * Who has search access to an element is calculated in advance and stored in the search index, see
 * SearchAccessCalculatorService. The calculation is only repeated when ownership, group membership or search access
 * relations change, not when something a condition depends on changes (the state of an element, its labels, ...), so
 * a conditional `HAS_SEARCH_ACCESS` would silently go stale.
 *
 * Handing out access is only possible with access which holds for the whole element and everything it owns, see
 * AccessGrantingRelationGuardService, so a conditional `HAS_GOVERN_ACCESS` would never be usable for it.
 */
class UnconditionalAccessOnlyElementPropertyChangeEventListener
{
    /**
     * @var string[]
     */
    public const array RELATION_TYPES = ['HAS_SEARCH_ACCESS', 'HAS_GOVERN_ACCESS'];

    /**
     * @var string[]
     */
    public const array CONDITION_PROPERTIES = ['onLabel', 'onParentLabel', 'onState', 'onCreatedByUser'];

    public function __construct(
        private Client400ForbiddenPropertyExceptionFactory $client400ForbiddenPropertyExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (!in_array($event->getLabelOrType(), self::RELATION_TYPES, true)) {
            return;
        }
        $changedProperties = $event->getChangedProperties();
        foreach (self::CONDITION_PROPERTIES as $propertyName) {
            // null removes a condition, which is always fine
            if (null !== ($changedProperties[$propertyName] ?? null)) {
                throw $this->client400ForbiddenPropertyExceptionFactory->createFromTemplate($propertyName);
            }
        }
    }
}
