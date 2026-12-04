<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Exception\Client400ForbiddenPropertyException;
use App\Exception\Client400MissingPropertyException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Helper\GeoJsonHelper;
use App\Helper\JsonObjectHelper;
use App\Helper\MixedHelper;
use App\Helper\Rfc3339Helper;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;
use App\Type\Uuid;
use DateTimeInterface;

use function Safe\json_encode;

/**
 * Validates the properties which are written to an element against the schema of its type.
 *
 * - mode `auto`: nothing is validated.
 * - mode `partial`: properties which are defined by the schema have to match their definition, all others are free.
 * - mode `strict`: additionally, properties which are not defined by the schema are rejected, also in nested objects:
 *   an object without `additionalProperties` only accepts its defined properties, `"additionalProperties": true`
 *   allows further ones explicitly. In the other modes objects accept further properties by default.
 *
 * `null` removes a property in the API, so it is always accepted, except for required properties.
 *
 * @psalm-suppress RedundantCastGivenDocblockType
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedArgument
 */
class SchemaPropertyValidationService
{
    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client400ForbiddenPropertyExceptionFactory $client400ForbiddenPropertyExceptionFactory,
        private Client400MissingPropertyExceptionFactory $client400MissingPropertyExceptionFactory,
    ) {
    }

    /**
     * @param array<string, mixed>      $changedProperties  the properties of the request
     * @param array<string, mixed>|null $existingProperties the properties which the element has before the request
     *                                                      is applied, null if the element is created
     *
     * @throws Client400BadContentException
     * @throws Client400ForbiddenPropertyException
     * @throws Client400MissingPropertyException
     */
    public function validate(SchemaDefinition $schema, array $changedProperties, ?array $existingProperties, ?StorageLayout $layout = null): void
    {
        if (SchemaMode::AUTO === $schema->getMode()) {
            return;
        }
        if (null !== $layout) {
            $this->assertStringsFitTheGraph($layout, $changedProperties);
        }
        $definitions = $schema->getProperties();
        /** @psalm-suppress MixedAssignment */
        foreach ($changedProperties as $name => $value) {
            $name = (string) $name;
            if (!array_key_exists($name, $definitions)) {
                if (SchemaMode::STRICT === $schema->getMode() && null !== $value) {
                    throw $this->client400ForbiddenPropertyExceptionFactory->createFromTemplate($name);
                }
                continue;
            }
            if (null === $value) {
                continue;
            }
            $this->validateValue($name, $value, $definitions[$name], false, SchemaMode::STRICT === $schema->getMode());
        }
        foreach ($definitions as $name => $definition) {
            if (true !== ($definition['required'] ?? false)) {
                continue;
            }
            $value = array_key_exists($name, $changedProperties) ? $changedProperties[$name] : ($existingProperties[$name] ?? null);
            if (null === $value) {
                throw $this->client400MissingPropertyExceptionFactory->createFromTemplate((string) $name, 'a value which is not null');
            }
        }
    }

    /**
     * Strings which a schema places in the graph database are limited in length, without a placement longer strings are
     * stored in the document database instead, see {@see StorageLayout::LONG_STRING_LENGTH}.
     *
     * @param array<string, mixed> $changedProperties
     *
     * @throws Client400BadContentException
     */
    private function assertStringsFitTheGraph(StorageLayout $layout, array $changedProperties): void
    {
        foreach ($changedProperties as $name => $value) {
            if (!is_string($value) || mb_strlen($value) <= StorageLayout::LONG_STRING_LENGTH) {
                continue;
            }
            $placement = $layout->getPlacement((string) $name, $value);
            if (StorageBackend::NEO4J === $placement->storage && $placement->configured) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate((string) $name, sprintf('string with at most %d characters, the schema stores the property in graph', StorageLayout::LONG_STRING_LENGTH), sprintf('string with %d characters', mb_strlen($value)));
            }
        }
    }

    /**
     * @param array<string, mixed> $definition
     * @param bool                 $nested     whether the value is part of another value (object, list), where datetimes are
     *                                         strings: only top level values are converted to datetimes before validation
     * @param bool                 $strict     whether the schema is `strict`, then objects only accept further
     *                                         properties if their definition allows them
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function validateValue(string $path, mixed $value, array $definition, bool $nested, bool $strict): void
    {
        $type = MixedHelper::toString($definition['type'] ?? '');
        // an empty object is valid where objects are, and nowhere else
        $isEmptyObject = JsonObjectHelper::isEmptyObject($value);
        if ($isEmptyObject) {
            $value = [];
        }
        $propertyType = SchemaPropertyType::tryFrom($type);
        // unknown types are rejected when a schema is parsed
        $valid = null === $propertyType || match ($propertyType) {
            SchemaPropertyType::BOOLEAN => is_bool($value),
            SchemaPropertyType::INTEGER => is_int($value),
            SchemaPropertyType::NUMBER => is_int($value) || is_float($value),
            SchemaPropertyType::STRING => is_string($value) && (!is_int($definition['maxLength'] ?? null) || mb_strlen($value) <= $definition['maxLength']) && (!is_array($definition['enum'] ?? null) || in_array($value, $definition['enum'], true)),
            SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => GeoJsonHelper::isValid($value, GeoJsonHelper::getGeometryType($propertyType->value) ?? '', is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 2),
            SchemaPropertyType::ELEMENT_ID => is_string($value) && Uuid::isValid($value),
            SchemaPropertyType::DATETIME => $nested ? is_string($value) && null !== Rfc3339Helper::parse($value) : $value instanceof DateTimeInterface,
            SchemaPropertyType::OBJECT => is_array($value) && (array_is_list($value) ? [] === $value : true),
            SchemaPropertyType::LIST => !$isEmptyObject && is_array($value) && array_is_list($value),
            SchemaPropertyType::VECTOR => !$isEmptyObject && $this->isValidVector($value, $definition),
        };
        if (!$valid) {
            $description = is_array($definition['enum'] ?? null) ? sprintf('one of %s', json_encode($definition['enum'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : $this->describe($type);
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, $description, $value);
        }
        if ('object' === $type && is_array($value) && ($strict || is_array($definition['properties'] ?? null) || array_key_exists('additionalProperties', $definition))) {
            /** @var array<string, mixed> $nestedValue */
            $nestedValue = $value;
            /** @var array<string, mixed> $nestedDefinitions */
            $nestedDefinitions = is_array($definition['properties'] ?? null) ? $definition['properties'] : [];
            $additionalProperties = $definition['additionalProperties'] ?? !$strict;
            $this->validateNestedObject($path, $nestedValue, $nestedDefinitions, is_array($additionalProperties) ? $additionalProperties : false !== $additionalProperties, $strict);
        }
        if ('list' === $type && is_array($value) && is_array($definition['items'] ?? null)) {
            /** @var array<string, mixed> $itemDefinition */
            $itemDefinition = $definition['items'];
            /** @psalm-suppress MixedAssignment */
            foreach ($value as $index => $item) {
                if (null === $item) {
                    if (true !== ($itemDefinition['nullable'] ?? false)) {
                        throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('%s[%d]', $path, $index), $this->describe(MixedHelper::toString($itemDefinition['type'] ?? '')), $item);
                    }
                    continue;
                }
                $this->validateValue(sprintf('%s[%d]', $path, $index), $item, $itemDefinition, true, $strict);
            }
        }
    }

    /**
     * @param array<string, mixed>         $value
     * @param array<string, mixed>         $definitions
     * @param bool|array<array-key, mixed> $additionalProperties
     */
    private function validateNestedObject(string $path, array $value, array $definitions, bool|array $additionalProperties, bool $strict): void
    {
        if (true !== $additionalProperties) {
            $this->validateAdditionalProperties($path, $value, $definitions, $additionalProperties, $strict);
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($definitions as $name => $definition) {
            $name = (string) $name;
            if (!is_array($definition)) {
                continue;
            }
            $nested = $value[$name] ?? null;
            if (null === $nested) {
                if (true === ($definition['required'] ?? false)) {
                    throw $this->client400MissingPropertyExceptionFactory->createFromTemplate($path.'.'.$name, 'a value which is not null');
                }
                continue;
            }
            /** @var array<string, mixed> $propertyDefinition */
            $propertyDefinition = $definition;
            $this->validateValue($path.'.'.$name, $nested, $propertyDefinition, true, $strict);
        }
    }

    /**
     * @param array<string, mixed>          $value
     * @param array<string, mixed>          $definitions
     * @param false|array<array-key, mixed> $additionalProperties
     */
    private function validateAdditionalProperties(string $path, array $value, array $definitions, false|array $additionalProperties, bool $strict): void
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $name => $item) {
            $name = (string) $name;
            if (array_key_exists($name, $definitions)) {
                continue;
            }
            // like for defined properties, null means that the property is not there
            if (null === $item) {
                continue;
            }
            if (false === $additionalProperties) {
                throw $this->client400ForbiddenPropertyExceptionFactory->createFromTemplate($path.'.'.$name);
            }
            /** @var array<string, mixed> $additionalDefinition */
            $additionalDefinition = $additionalProperties;
            $this->validateValue($path.'.'.$name, $item, $additionalDefinition, true, $strict);
        }
    }

    private function describe(string $type): string
    {
        $propertyType = SchemaPropertyType::tryFrom($type);
        if (null === $propertyType) {
            return $type;
        }

        return match ($propertyType) {
            SchemaPropertyType::BOOLEAN => 'boolean',
            SchemaPropertyType::INTEGER => 'integer',
            SchemaPropertyType::NUMBER => 'number',
            SchemaPropertyType::STRING => 'string',
            SchemaPropertyType::POINT => 'GeoJSON or WKT point, e.g. {"type": "Point", "coordinates": [13.4, 52.5]} or POINT (13.4 52.5) (longitude, latitude)',
            SchemaPropertyType::LINESTRING => 'GeoJSON or WKT line string, with at least 2 positions',
            SchemaPropertyType::POLYGON => 'GeoJSON or WKT polygon, whose rings are closed',
            SchemaPropertyType::MULTIPOINT => 'GeoJSON or WKT multi point, with at least 1 position',
            SchemaPropertyType::MULTILINESTRING => 'GeoJSON or WKT multi line string, with at least 1 line string of at least 2 positions',
            SchemaPropertyType::MULTIPOLYGON => 'GeoJSON or WKT multi polygon, with at least 1 polygon whose rings are closed',
            SchemaPropertyType::ELEMENT_ID => 'element id, e.g. 02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr',
            SchemaPropertyType::DATETIME => 'datetime string in RFC 3339 format with a numeric offset or Z, e.g. 2026-01-31T12:00:00+00:00 or 2026-01-31T12:00:00Z',
            SchemaPropertyType::OBJECT => 'object',
            SchemaPropertyType::LIST => 'list',
            SchemaPropertyType::VECTOR => 'vector, a list of numbers with the defined number of dimensions',
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function isValidVector(mixed $value, array $definition): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        $dimensions = is_int($definition['dimensions'] ?? null) ? $definition['dimensions'] : 0;
        $elementType = $definition['elementType'] ?? 'float';
        $expectedLength = 'bit' === $elementType ? intdiv($dimensions, 8) : $dimensions;
        if (count($value) !== $expectedLength) {
            return false;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($value as $item) {
            $valid = 'float' === $elementType
                ? (is_int($item) || is_float($item)) && is_finite((float) $item)
                : is_int($item) && $item >= -128 && $item <= 127;
            if (!$valid) {
                return false;
            }
        }

        return true;
    }
}
