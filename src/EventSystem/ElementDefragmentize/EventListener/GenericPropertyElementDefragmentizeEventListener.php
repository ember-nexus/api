<?php

declare(strict_types=1);

namespace App\EventSystem\ElementDefragmentize\EventListener;

use App\EventSystem\ElementDefragmentize\Event\NodeElementDefragmentizeEvent;
use App\EventSystem\ElementDefragmentize\Event\RelationElementDefragmentizeEvent;
use App\Helper\JsonObjectHelper;
use App\Helper\ReservedPropertyNameHelper;
use App\Service\Placement\Neo4jValueCodec;
use App\Service\Placement\StorageLayoutService;
use Laudis\Neo4j\Types\Date as LaudisDate;
use Laudis\Neo4j\Types\DateTime as LaudisDateTime;
use Laudis\Neo4j\Types\DateTimeZoneId as LaudisDateTimeZoneId;
use Laudis\Neo4j\Types\LocalDateTime as LaudisLocalDateTime;
use Laudis\Neo4j\Types\LocalTime as LaudisLocalTime;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class GenericPropertyElementDefragmentizeEventListener
{
    public function __construct(
        private StorageLayoutService $storageLayoutService,
        private Neo4jValueCodec $neo4jValueCodec,
    ) {
    }

    #[AsEventListener]
    public function onNodeElementDefragmentizeEvent(NodeElementDefragmentizeEvent $event): void
    {
        $this->handleEvent($event);
    }

    #[AsEventListener]
    public function onRelationElementDefragmentizeEvent(RelationElementDefragmentizeEvent $event): void
    {
        $this->handleEvent($event);
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function handleEvent(NodeElementDefragmentizeEvent|RelationElementDefragmentizeEvent $event): void
    {
        $cypherFragment = $event->getCypherFragment();
        $documentFragment = $event->getDocumentFragment();
        if ($event instanceof NodeElementDefragmentizeEvent) {
            $element = $event->getNodeElement();
            $layout = $this->storageLayoutService->getLayout($event->getCypherFragment()->getLabels()[0] ?? '');
        } else {
            $element = $event->getRelationElement();
            $layout = $this->storageLayoutService->getLayout($event->getCypherFragment()->getType() ?? '');
        }
        $documentProperties = [];
        if ($documentFragment) {
            $documentProperties = $documentFragment->getProperties();
            $documentProperties = ReservedPropertyNameHelper::removeReservedPropertyNamesFromArray($documentProperties);
            foreach ($documentProperties as $key => $value) {
                // empty documents stay empty objects (stdClass) instead of becoming empty lists
                if (($value instanceof BSONArray) || ($value instanceof BSONDocument)) {
                    $documentProperties[$key] = JsonObjectHelper::fromDatabase($value);
                }
            }
            $element->addProperties($documentProperties);
        }
        $cypherProperties = $cypherFragment->getProperties();
        $cypherProperties = ReservedPropertyNameHelper::removeReservedPropertyNamesFromArray($cypherProperties);
        foreach ($cypherProperties as $key => $value) {
            $cypherProperties[$key] = $value = $this->neo4jValueCodec->decode($layout->getDefinition($key), $value);
            if ($value instanceof LaudisDateTimeZoneId) {
                $cypherProperties[$key] = $value->toDateTime();
            }
            if ($value instanceof LaudisDateTime) {
                $cypherProperties[$key] = $value->toDateTime();
            }
            if ($value instanceof LaudisDate) {
                $cypherProperties[$key] = $value->toDateTime();
            }
            if ($value instanceof LaudisLocalDateTime) {
                $cypherProperties[$key] = $value->toDateTime();
            }
            if ($value instanceof LaudisLocalTime) {
                $cypherProperties[$key] = $value->toArray();
            }
            // remove placeholder values from neo4j for non-scalar properties
            if (is_bool($value)) {
                if (true === $value && array_key_exists($key, $documentProperties)) {
                    unset($cypherProperties[$key]);
                }
            }
        }
        $element->addProperties($cypherProperties);
        foreach ($element->getProperties() as $key => $value) {
            if (null === $value) {
                $element->removeProperty($key);
            }
        }
    }
}
