<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Service\Schema\BuiltInSchemaProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Schemas, their revisions and migrations are written by the API itself. The generic element endpoints can't change
 * them, schemas are changed with the `/schema` endpoints.
 */
class SchemaElementPropertyChangeEventListener
{
    public function __construct(
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (!in_array($event->getLabelOrType(), BuiltInSchemaProvider::MANAGED_TYPES, true)) {
            return;
        }
        $endpoints = BuiltInSchemaProvider::WORKER_LABEL === $event->getLabelOrType() ? 'worker' : 'schema';
        throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("Elements of the type '%s' can't be changed with the generic element endpoints, use the %s endpoints.", $event->getLabelOrType(), $endpoints));
    }
}
