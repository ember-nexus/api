<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\TypeWriteLockService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Writes of elements are refused with a `423` while the databases of their type are prepared for its schema, see
 * {@see TypeWriteLockService}.
 */
class TypeWriteLockElementPropertyChangeEventListener
{
    public function __construct(
        private TypeWriteLockService $typeWriteLockService,
    ) {
    }

    #[AsEventListener(priority: 100)]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (in_array($event->getLabelOrType(), BuiltInSchemaProvider::MANAGED_TYPES, true)) {
            return;
        }
        $this->typeWriteLockService->assertNotLocked($event->getLabelOrType());
    }
}
