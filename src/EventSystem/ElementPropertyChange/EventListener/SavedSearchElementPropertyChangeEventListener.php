<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Service\Search\SavedSearchQueryValidationService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The pipeline of a `SavedSearch` is stored in `data.query`, every write to it is validated. `null` removes the
 * property, which is always fine; a saved search without a query can not be run.
 */
class SavedSearchElementPropertyChangeEventListener
{
    public const string LABEL = 'SavedSearch';
    public const string QUERY_PROPERTY = 'query';

    public function __construct(
        private SavedSearchQueryValidationService $savedSearchQueryValidationService,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (self::LABEL !== $event->getLabelOrType()) {
            return;
        }
        $changedProperties = $event->getChangedProperties();
        if (null === ($changedProperties[self::QUERY_PROPERTY] ?? null)) {
            return;
        }
        $this->savedSearchQueryValidationService->validate($changedProperties[self::QUERY_PROPERTY]);
    }
}
