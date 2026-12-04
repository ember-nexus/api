<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\GeoValueConverter;
use App\Service\Schema\SchemaService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Geo properties are stored as GeoJSON, WKT strings which clients send are converted before the schema validates them.
 */
class GeoElementPropertyChangeEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private GeoValueConverter $geoValueConverter,
    ) {
    }

    #[AsEventListener(priority: -5)]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (in_array($event->getLabelOrType(), BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return;
        }
        $schema = $this->schemaService->getEffective($event->getLabelOrType());
        if (null === $schema) {
            return;
        }
        $event->setChangedProperties($this->geoValueConverter->normalizeInput($schema->getProperties(), $event->getChangedProperties()));
    }
}
