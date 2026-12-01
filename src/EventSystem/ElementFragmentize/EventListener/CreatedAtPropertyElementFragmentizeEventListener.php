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

class CreatedAtPropertyElementFragmentizeEventListener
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
        if (!$element->hasProperty('createdAt')) {
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate('Server must set createdAt property before persisting element');
        }
        $created = $element->getProperty('createdAt');
        if ($created instanceof DateTimeZoneId) {
            $created = $created->toDateTime();
        }
        if (!($created instanceof DateTimeInterface)) {
            if (is_object($created)) {
                $type = get_class($created);
            } else {
                $type = gettype($created);
            }
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate("Unable to get datetime info from createdAt property of type '".$type."'.", ['createdAt' => $created]);
        }
        $cypherFragment->addProperty('createdAt', $created);
        $mongoFragment->addProperty('createdAt', new UTCDateTime($created));
        $elasticFragment->addProperty('createdAt', $created->format(DateTime::ATOM));
    }
}
