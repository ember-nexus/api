<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFragmentize\EventListener;

use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\Event\RelationElementFragmentizeEvent;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use DateTime;
use DateTimeInterface;
use Laudis\Neo4j\Types\DateTimeZoneId;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class UpdatedAtPropertyElementFragmentizeEventListener
{
    public function __construct(
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    #[AsEventListener]
    public function onNodeElementFragmentizeEvent(NodeElementFragmentizeEvent $event): void
    {
        $this->handleEvent($event);
    }

    #[AsEventListener]
    public function onRelationElementFragmentizeEvent(RelationElementFragmentizeEvent $event): void
    {
        $this->handleEvent($event);
    }

    private function handleEvent(NodeElementFragmentizeEvent|RelationElementFragmentizeEvent $event): void
    {
        $cypherFragment = $event->getCypherFragment();
        $mongoFragment = $event->getMongoFragment();
        $elasticFragment = $event->getElasticFragment();
        if ($event instanceof NodeElementFragmentizeEvent) {
            $element = $event->getNodeElement();
        } else {
            $element = $event->getRelationElement();
        }
        if (!$element->hasProperty('updatedAt')) {
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate('Server must set updatedAt property before persisting element.');
        }
        $updated = $element->getProperty('updatedAt');
        if ($updated instanceof DateTimeZoneId) {
            $updated = $updated->toDateTime();
        }
        if (!($updated instanceof DateTimeInterface)) {
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate("Unable to get datetime info from updatedAt property of type '".get_debug_type($updated)."'.", ['updatedAt' => $updated]);
        }
        $cypherFragment->addProperty('updatedAt', $updated);
        $mongoFragment->addProperty('updatedAt', new UTCDateTime($updated));
        $elasticFragment->addProperty('updatedAt', $updated->format(DateTime::ATOM));
    }
}
