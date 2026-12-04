<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementsCreatedEvent;
use App\Service\Schema\SchemaService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Throwable;

/**
 * Every type has a schema. If elements of a type are created and nobody defined its schema, an empty `auto` schema is
 * created, so that the schema nodes are the complete list of the types of the instance.
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 */
class SchemaForCreatedTypesEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onElementsCreatedEvent(ElementsCreatedEvent $event): void
    {
        foreach ($event->getCreatedTypes() as $type => $kind) {
            try {
                $this->schemaService->ensureSchemaForType($kind, (string) $type);
            } catch (Throwable $throwable) {
                // the elements are written already, the schema is created with the next write of the type or by schema:sync
                $this->logger->warning('Unable to create the schema of a type.', ['type' => (string) $type, 'exception' => $throwable]);
            }
        }
    }
}
