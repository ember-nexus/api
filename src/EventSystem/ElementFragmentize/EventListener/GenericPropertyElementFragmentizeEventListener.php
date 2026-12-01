<?php

declare(strict_types=1);

namespace App\EventSystem\ElementFragmentize\EventListener;

use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\Event\RelationElementFragmentizeEvent;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\Placement\Neo4jValueCodec;
use App\Service\Placement\StorageLayoutService;
use App\Type\Schema\PropertyPlacement;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;
use DateTime;
use DateTimeInterface;
use Laudis\Neo4j\Types\Date as LaudisDate;
use Laudis\Neo4j\Types\DateTime as LaudisDateTime;
use Laudis\Neo4j\Types\DateTimeZoneId as LaudisDateTimeZoneId;
use Laudis\Neo4j\Types\LocalDateTime as LaudisLocalDateTime;
use Laudis\Neo4j\Types\LocalTime as LaudisLocalTime;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class GenericPropertyElementFragmentizeEventListener
{
    public function __construct(
        private StorageLayoutService $storageLayoutService,
        private Neo4jValueCodec $neo4jValueCodec,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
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

    /**
     * Every property is written to the search document, and is stored in exactly one database, which the
     * {@see StorageLayout} of its type decides:
     *
     * - Neo4j stores scalars and, if the schema asks for it, geometries and vectors in their native types,
     * - MongoDB stores structured values and long strings, structured values have a placeholder in Neo4j.
     *
     * @psalm-suppress MixedAssignment
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function handleEvent(NodeElementFragmentizeEvent|RelationElementFragmentizeEvent $event): void
    {
        $cypherFragment = $event->getCypherFragment();
        $mongoFragment = $event->getMongoFragment();
        $elasticFragment = $event->getElasticFragment();
        if ($event instanceof NodeElementFragmentizeEvent) {
            $element = $event->getNodeElement();
            $layout = $this->storageLayoutService->getLayout($element->getLabel() ?? '');
        } else {
            $element = $event->getRelationElement();
            $layout = $this->storageLayoutService->getLayout($element->getType() ?? '');
        }
        foreach ($element->getProperties() as $name => $value) {
            $elasticFragment->addProperty($name, $this->toSearchValue($value));
            if (is_null($value)) {
                $mongoFragment->addProperty($name, $value);
                $cypherFragment->addProperty($name, $value);
                continue;
            }
            $placement = $layout->getPlacement($name, $value);
            $isDocumentValue = is_array($value) || (is_object($value) && !$this->isGraphObject($value));
            if (StorageBackend::NEO4J === $placement->storage) {
                $nativeValue = $this->neo4jValueCodec->encode($layout->getDefinition($name), $value);
                if (null !== $nativeValue) {
                    $cypherFragment->addProperty($name, $nativeValue);
                    continue;
                }
                if ($placement->configured) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Property '%s' is configured to be stored in the graph database (storage 'graph'), but its value of type %s can not be stored there.", $name, get_debug_type($value)), ['property' => $name]);
                }
                // Neo4j can not store the value, e.g. a document, and nothing configured it to be there
                $placement = new PropertyPlacement(StorageBackend::MONGODB, $placement->search, $placement->configured);
            }
            if (StorageBackend::MONGODB === $placement->storage) {
                $mongoFragment->addProperty($name, $value);
                if ($isDocumentValue) {
                    $cypherFragment->addProperty($name, true);
                }
                continue;
            }
            throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate(sprintf("Unknown data type '%s'.", get_debug_type($value)), ['value' => $value]);
        }
    }

    /**
     * Dates are stored in the typed form of the database and as ISO 8601 strings in the search document.
     */
    private function toSearchValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format(DateTime::ATOM),
            $value instanceof LaudisDateTimeZoneId, $value instanceof LaudisDateTime, $value instanceof LaudisDate, $value instanceof LaudisLocalDateTime => $value->toDateTime()->format(DateTime::ATOM),
            $value instanceof LaudisLocalTime => $value->toArray(),
            default => $value,
        };
    }

    private function isGraphObject(object $value): bool
    {
        return $value instanceof DateTimeInterface
            || $value instanceof LaudisDateTimeZoneId
            || $value instanceof LaudisDateTime
            || $value instanceof LaudisDate
            || $value instanceof LaudisLocalDateTime
            || $value instanceof LaudisLocalTime;
    }
}
