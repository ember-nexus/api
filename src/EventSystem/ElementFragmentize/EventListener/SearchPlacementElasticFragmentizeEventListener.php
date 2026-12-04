<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFragmentize\EventListener;

use App\Contract\PropertyPlacementResolverInterface;
use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\Event\RelationElementFragmentizeEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Syndesi\ElasticDataStructures\Contract\DocumentInterface as ElasticDocumentInterface;

/**
 * Removes the properties from the search document which the placement resolver does not want in the search.
 *
 * Must run after the listeners which fill the Elasticsearch fragment, e.g. the generic property listener.
 */
class SearchPlacementElasticFragmentizeEventListener
{
    /**
     * The identifier of a document is stored as a pseudo property of the fragment, it is the identity of the document
     * and not one of its properties.
     */
    private const string DOCUMENT_IDENTIFIER_PROPERTY = '_id';

    public function __construct(
        private PropertyPlacementResolverInterface $propertyPlacementResolver,
    ) {
    }

    #[AsEventListener(priority: -100)]
    public function onNodeElementFragmentizeEvent(NodeElementFragmentizeEvent $event): void
    {
        $this->removeExcludedProperties($event->getNodeElement()->getLabel(), $event->getElasticFragment());
    }

    #[AsEventListener(priority: -100)]
    public function onRelationElementFragmentizeEvent(RelationElementFragmentizeEvent $event): void
    {
        $this->removeExcludedProperties($event->getRelationElement()->getType(), $event->getElasticFragment());
    }

    private function removeExcludedProperties(?string $typeName, ElasticDocumentInterface $elasticFragment): void
    {
        foreach (array_keys($elasticFragment->getProperties()) as $property) {
            if (self::DOCUMENT_IDENTIFIER_PROPERTY !== $property && !$this->propertyPlacementResolver->isIncludedInSearch($typeName, $property)) {
                $elasticFragment->removeProperty($property);
            }
        }
    }
}
