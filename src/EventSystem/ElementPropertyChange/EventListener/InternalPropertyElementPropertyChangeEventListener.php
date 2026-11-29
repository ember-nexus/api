<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

use function str_starts_with;

/**
 * Properties starting with `_` are internal: they are calculated or set by the API itself, e.g.
 * `_usersWithSearchAccess` and `_groupsWithSearchAccess`, which decide who finds an element in the search, or the
 * hashes of passwords and tokens. Requests may never write them, whatever the element type.
 */
class InternalPropertyElementPropertyChangeEventListener
{
    public const string PREFIX = '_';

    public function __construct(
        private Client400ForbiddenPropertyExceptionFactory $client400ForbiddenPropertyExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        foreach (array_keys($event->getChangedProperties()) as $propertyName) {
            if (str_starts_with($propertyName, self::PREFIX)) {
                throw $this->client400ForbiddenPropertyExceptionFactory->createFromTemplate($propertyName);
            }
        }
    }
}
