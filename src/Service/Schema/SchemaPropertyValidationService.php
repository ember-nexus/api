<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Exception\Client400ForbiddenPropertyException;
use App\Exception\Client400MissingPropertyException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Helper\MixedHelper;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use DateTimeInterface;

/**
 * Validates the properties which are written to an element against the schema of its type.
 *
 * - mode `auto`: nothing is validated.
 * - mode `partial`: properties which are defined by the schema have to match their definition, all others are free.
 * - mode `strict`: additionally, properties which are not defined by the schema are rejected.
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
    public function validate(SchemaDefinition $schema, array $changedProperties, ?array $existingProperties): void
    {
        if (SchemaMode::AUTO === $schema->getMode()) {
            return;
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
            $this->validateValue($name, $value, $definitions[$name]);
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
     * @param array<string, mixed> $definition
     */
    private function validateValue(string $path, mixed $value, array $definition): void
    {
        $type = MixedHelper::toString($definition['type'] ?? '');
        $valid = match ($type) {
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'keyword', 'string', 'text' => is_string($value),
            'datetime' => $value instanceof DateTimeInterface,
            'object' => is_array($value) && (array_is_list($value) ? [] === $value : true),
            'list' => is_array($value) && array_is_list($value),
            'vector' => $this->isValidVector($value, $definition),
            default => true,
        };
        if (!$valid) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, $this->describe($type), $value);
        }
        if ('object' === $type && is_array($value) && is_array($definition['properties'] ?? null)) {
            /** @var array<string, mixed> $nestedValue */
            $nestedValue = $value;
            /** @var array<string, mixed> $nestedDefinitions */
            $nestedDefinitions = $definition['properties'];
            $this->validateNestedObject($path, $nestedValue, $nestedDefinitions);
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
                $this->validateValue(sprintf('%s[%d]', $path, $index), $item, $itemDefinition);
            }
        }
    }

    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed> $definitions
     */
    private function validateNestedObject(string $path, array $value, array $definitions): void
    {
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
            $this->validateValue($path.'.'.$name, $nested, $propertyDefinition);
        }
    }

    private function describe(string $type): string
    {
        return match ($type) {
            'boolean' => 'boolean',
            'integer' => 'integer',
            'number' => 'number',
            'keyword', 'string', 'text' => 'string',
            'datetime' => 'datetime string in ISO 8601 format, e.g. 2026-01-31T12:00:00+00:00',
            'object' => 'object',
            'list' => 'list',
            'vector' => 'vector, a list of numbers with the defined number of dimensions',
            default => $type,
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
