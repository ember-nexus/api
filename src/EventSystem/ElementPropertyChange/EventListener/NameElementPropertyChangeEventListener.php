<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\WebDav\WebDavNameService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Names must not end with a complete UUID in parentheses, `(<uuid>)`: that is the unambiguous full form which the WebDAV tree
 * generates for conflicting names. Names which are or contain a UUID otherwise are common and fine.
 */
class NameElementPropertyChangeEventListener
{
    public function __construct(
        private WebDavNameService $webDavNameService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        $name = $event->getChangedProperties()['name'] ?? null;
        if (!is_string($name) || !$this->webDavNameService->endsWithFullUuidSuffix($name)) {
            return;
        }
        throw $this->client400BadContentExceptionFactory->createFromDetail("The property 'name' must not end with a complete UUID in parentheses.");
    }
}
