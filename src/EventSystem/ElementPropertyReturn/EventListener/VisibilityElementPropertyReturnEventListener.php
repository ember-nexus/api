<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyReturn\EventListener;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\Service\Schema\SchemaService;
use App\Type\Schema\PropertyVisibility;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Properties which the schema of the type marks as `hidden` or `internal` are not part of element responses: GET
 * element, collections, the element hydration search step and the schema related nodes. They stay stored, searchable
 * and, for hidden ones, visible to rules.
 */
class VisibilityElementPropertyReturnEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
    ) {
    }

    #[AsEventListener]
    public function onElementPropertyReturnEvent(ElementPropertyReturnEvent $event): void
    {
        $element = $event->getElement();
        if ($element instanceof NodeElementInterface) {
            $type = $element->getLabel();
        } elseif ($element instanceof RelationElementInterface) {
            $type = $element->getType();
        } else {
            return;
        }
        if (null === $type) {
            return;
        }
        $schema = $this->schemaService->getEffective($type);
        if (null === $schema) {
            return;
        }
        foreach ($schema->getProperties() as $name => $definition) {
            if (PropertyVisibility::PUBLIC !== PropertyVisibility::fromDefinition($definition)) {
                $event->addBlockedProperty($name);
            }
        }
    }
}
