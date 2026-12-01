<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaPropertyValidationService;
use App\Service\Schema\SchemaRuleService;
use App\Service\Schema\SchemaService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Every write to an element is validated synchronously against the schema of its type: first the properties, then the
 * rules.
 */
class SchemaValidationElementPropertyChangeEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private SchemaPropertyValidationService $schemaPropertyValidationService,
        private SchemaRuleService $schemaRuleService,
        private StorageLayoutService $storageLayoutService,
    ) {
    }

    #[AsEventListener(priority: -10)]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        if (in_array($event->getLabelOrType(), BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return;
        }
        $schema = $this->schemaService->getEffective($event->getLabelOrType());
        if (null === $schema) {
            return;
        }
        $element = $event->getElement();
        $existingProperties = null === $element ? null : $element->getProperties();
        $this->schemaPropertyValidationService->validate($schema, $event->getChangedProperties(), $existingProperties, $this->storageLayoutService->getLayout($event->getLabelOrType()));
        // rules run last, they can rely on the properties being valid
        $this->schemaRuleService->evaluate($schema, $event->getChangedProperties(), $existingProperties, $event->getPreviousProperties());
    }
}
