<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\EventSystem\NormalizedValueToRawValue\Event\NormalizedValueToRawValueEvent;
use App\Helper\SchemaResponseShapeHelper;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\GeoValueConverter;
use App\Service\Schema\SchemaService;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ElementToRawService
{
    /**
     * The properties which the API sets on every element. In responses they are located together at the end of `data`, in
     * this order.
     */
    private const array TRAILING_PROPERTIES = ['createdAt', 'createdBy', 'updatedAt', 'updatedBy'];

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private GeoValueConverter $geoValueConverter,
        private ResponsePreferenceService $responsePreferenceService,
    ) {
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @param bool $applyPropertyBlacklist Whether to honor the property blacklists collected for the element (e.g.
     *                                     a Token's `hash` or a User's `_passwordHash`), keeping them out of HTTP
     *                                     responses. Callers that need the full, unfiltered data for internal
     *                                     purposes must pass `false` so it can be restored without losing those
     *                                     properties.
     *
     * @return array<string, mixed>
     */
    public function elementToRaw(NodeElementInterface|RelationElementInterface $element, bool $applyPropertyBlacklist = true): array
    {
        $rawData = [
            'type' => null,
            'id' => $element->getId()?->toString(),
            'externalId' => null,
            'start' => null,
            'end' => null,
            'data' => [],
            'file' => null,
        ];

        if ($element instanceof NodeElementInterface) {
            $rawData['type'] = $element->getLabel();
            unset($rawData['start']);
            unset($rawData['end']);
        }
        if ($element instanceof RelationElementInterface) {
            $rawData['type'] = $element->getType();
            $rawData['start'] = $element->getStart()?->toString();
            $rawData['end'] = $element->getEnd()?->toString();
        }

        // backups keep the stored property instead
        $externalId = $applyPropertyBlacklist ? ExternalIdPropertyHelper::get($element) : null;
        if (null === $externalId) {
            unset($rawData['externalId']);
        } else {
            $rawData['externalId'] = $externalId->toArray();
        }

        if ($applyPropertyBlacklist) {
            $elementPropertyReturnEvent = new ElementPropertyReturnEvent($element);
            $this->eventDispatcher->dispatch($elementPropertyReturnEvent);
            $normalizedProperties = $this->formatGeoProperties((string) $rawData['type'], $elementPropertyReturnEvent->getElementPropertiesWhichAreNotOnBlacklist());
        } else {
            $normalizedProperties = $element->getProperties();
        }

        foreach ($normalizedProperties as $normalizedPropertyName => $normalizedPropertyValue) {
            $normalizedValueToRawValueEvent = new NormalizedValueToRawValueEvent($normalizedPropertyValue);
            $this->eventDispatcher->dispatch($normalizedValueToRawValueEvent);
            $rawData['data'][$normalizedPropertyName] = $normalizedValueToRawValueEvent->getRawValue();
        }

        if ($applyPropertyBlacklist) {
            // tokens without capabilities do not store the property, clients always get the list
            if ('Token' === $rawData['type'] && !array_key_exists('capabilities', $rawData['data'])) {
                $rawData['data']['capabilities'] = [];
            }
            $rawData['data'] = $this->moveTrailingPropertiesToEnd(SchemaResponseShapeHelper::shape((string) $rawData['type'], $rawData['data']));
        }

        if (array_key_exists('file', $rawData['data'])) {
            $rawData['file'] = $rawData['data']['file'];
            unset($rawData['data']['file']);
        } else {
            unset($rawData['file']);
        }

        return $rawData;
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function moveTrailingPropertiesToEnd(array $data): array
    {
        foreach (self::TRAILING_PROPERTIES as $name) {
            if (array_key_exists($name, $data)) {
                $value = $data[$name];
                unset($data[$name]);
                $data[$name] = $value;
            }
        }

        return $data;
    }

    /**
     * Geo properties are returned in the format which the client prefers for the response, see
     * {@see ResponsePreferenceService}. Backups and other internal uses keep the stored GeoJSON.
     *
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function formatGeoProperties(string $type, array $properties): array
    {
        if (in_array($type, BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return $properties;
        }
        $format = $this->responsePreferenceService->getGeometryFormat();
        if (GeoValueConverter::FORMAT_GEOJSON === $format) {
            return $properties;
        }
        $schema = $this->schemaService->getEffective($type);

        return null === $schema ? $properties : $this->geoValueConverter->formatOutput($schema->getProperties(), $properties, $format);
    }
}
