<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFragmentize\EventListener;

use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\SavedSearchElementPropertyChangeEventListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Keeps the pipeline of a `SavedSearch` out of Elasticsearch.
 *
 * Whoever can search an element can also see highlights of it, but the query may be hidden from them: reading it needs
 * read access, while running it only needs execute access. Besides that, the steps of different pipelines have
 * different shapes (the query of a step is a string for one and an object for the other step type), which an
 * Elasticsearch index can not map.
 *
 * Must run after the generic property listener, which copies all properties to the Elasticsearch fragment.
 */
class SavedSearchElasticFragmentizeEventListener
{
    #[AsEventListener(priority: -100)]
    public function onNodeElementFragmentizeEvent(NodeElementFragmentizeEvent $event): void
    {
        if (SavedSearchElementPropertyChangeEventListener::LABEL !== $event->getNodeElement()->getLabel()) {
            return;
        }
        $event->getElasticFragment()->removeProperty(SavedSearchElementPropertyChangeEventListener::QUERY_PROPERTY);
    }
}
