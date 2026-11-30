<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFragmentize\EventListener;

use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\Service\Schema\BuiltInSchemaProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Keeps the definitions of schemas out of Elasticsearch. They are nested objects with property names chosen by
 * clients, which would add a field to the index mapping for every property of every schema, and the full definitions
 * inside of revisions are internal. The searchable part, e.g. name, kind, mode and version, stays.
 *
 * Must run after the generic property listener, which copies all properties to the Elasticsearch fragment.
 */
class SchemaElasticFragmentizeEventListener
{
    /**
     * @var array<string, list<string>>
     */
    public const array HIDDEN_PROPERTIES_BY_LABEL = [
        BuiltInSchemaProvider::SCHEMA_LABEL => ['properties', 'files', 'rules'],
        BuiltInSchemaProvider::SCHEMA_REVISION_LABEL => ['_before', '_after'],
    ];

    #[AsEventListener(priority: -100)]
    public function onNodeElementFragmentizeEvent(NodeElementFragmentizeEvent $event): void
    {
        $label = $event->getNodeElement()->getLabel();
        if (null === $label || !array_key_exists($label, self::HIDDEN_PROPERTIES_BY_LABEL)) {
            return;
        }
        foreach (self::HIDDEN_PROPERTIES_BY_LABEL[$label] as $propertyName) {
            $event->getElasticFragment()->removeProperty($propertyName);
        }
    }
}
