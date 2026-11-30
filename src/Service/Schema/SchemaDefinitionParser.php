<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaPropertyType;
use EmberNexusBundle\Service\EmberNexusConfiguration;

use function Safe\preg_match;

/**
 * Validates and normalizes the schema definition of a request body, i.e. `mode`, `properties` and `files`.
 *
 * Every property definition is normalized to contain `type`, `required` and `nullable`, so that two definitions can
 * be compared with `===`. Everything which is not known is rejected, a typo must not silently be ignored.
 *
 * @psalm-suppress MixedArgument
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
class SchemaDefinitionParser
{
    public const int MAX_DEPTH = 8;
    public const int MAX_PROPERTIES_PER_LEVEL = 256;
    public const int MAX_MIME_TYPES = 128;
    public const string PROPERTY_NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_\-]{0,127}$/D';
    public const string MIME_TYPE_REGEX = '/^(?:\*|[a-z0-9][a-z0-9!#$&^_.+\-]*)\/(?:\*|[a-z0-9][a-z0-9!#$&^_.+\-]*)$/Di';
    public const array RESERVED_PROPERTY_NAMES = ['id', 'type', 'start', 'end', 'file'];

    private const array DEFINITION_KEYS = ['mode', 'properties', 'files', 'rules'];
    public const int MAX_RULES = 16;
    public const string RULE_NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_\-]{0,63}$/D';
    public const int MAX_RULE_DESCRIPTION_LENGTH = 512;
    private const array PROPERTY_KEYS = ['type', 'required', 'nullable', 'properties', 'items', 'dimensions', 'elementType', 'similarity', 'indexed', 'elasticsearch'];
    private const array VECTOR_KEYS = ['dimensions', 'elementType', 'similarity', 'indexed'];
    public const array VECTOR_ELEMENT_TYPES = ['float', 'byte', 'bit'];
    public const array VECTOR_SIMILARITIES = ['cosine', 'dot_product', 'l2_norm', 'max_inner_product'];
    public const int MAX_VECTOR_DIMENSIONS = 4096;
    private const array FILES_KEYS = ['enabled', 'maxSize', 'mimeTypes'];

    public function __construct(
        private ElasticsearchPropertySettingsParser $elasticsearchPropertySettingsParser,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules: list<array<string, string>>}
     *
     * @throws Client400BadContentException
     */
    public function parseDefinition(array $body): array
    {
        $this->assertOnlyKnownKeys($body, self::DEFINITION_KEYS, '');
        if (!array_key_exists('mode', $body)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The schema requires the property 'mode', one of auto, partial and strict.");
        }
        $mode = is_string($body['mode']) ? SchemaMode::tryFrom($body['mode']) : null;
        if (null === $mode) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('mode', 'one of auto, partial and strict', $body['mode']);
        }

        $rawProperties = $body['properties'] ?? [];
        if (!is_array($rawProperties) || ([] !== $rawProperties && array_is_list($rawProperties))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('properties', 'object which maps property names to their definition', $rawProperties);
        }
        $properties = $this->parseProperties($rawProperties, 'properties', 1);
        if (SchemaMode::AUTO === $mode && [] !== $properties) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The mode 'auto' does not define properties, use 'partial' or 'strict' for schemas with properties.");
        }

        $files = null;
        if (array_key_exists('files', $body) && null !== $body['files']) {
            $files = $this->parseFiles($body['files']);
        }

        $rules = array_key_exists('rules', $body) && null !== $body['rules'] ? $this->parseRules($body['rules']) : [];

        return ['mode' => $mode, 'properties' => $properties, 'files' => $files, 'rules' => $rules];
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseRules(mixed $rawRules): array
    {
        if (!is_array($rawRules) || !array_is_list($rawRules) || count($rawRules) > self::MAX_RULES) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('rules', sprintf('list of at most %d rules, each with a name and an expression', self::MAX_RULES), $rawRules);
        }
        if ([] !== $rawRules && !$this->emberNexusConfiguration->isExpressionEnabled()) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Expressions are disabled on this instance, schemas can not define rules.');
        }
        $rules = [];
        $names = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawRules as $index => $rawRule) {
            $path = sprintf('rules[%d]', $index);
            if (!is_array($rawRule) || array_is_list($rawRule)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the properties name, expression and optionally description', $rawRule);
            }
            $this->assertOnlyKnownKeys($rawRule, ['name', 'expression', 'description'], $path);
            $name = $rawRule['name'] ?? null;
            if (!is_string($name) || 1 !== preg_match(self::RULE_NAME_REGEX, $name)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.name', 'string which starts with a letter, contains letters, digits, underscores and dashes and is at most 64 characters long', $name);
            }
            if (in_array($name, $names, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The rule name '%s' is used more than once.", $name));
            }
            $names[] = $name;
            $expression = $rawRule['expression'] ?? null;
            $maxLength = $this->emberNexusConfiguration->getExpressionMaxLength();
            if (!is_string($expression) || '' === trim($expression) || strlen($expression) > $maxLength) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.expression', sprintf('non-empty Expr expression with at most %d characters', $maxLength), is_string($expression) ? sprintf('string with %d characters', strlen($expression)) : $expression);
            }
            $rule = ['name' => $name, 'expression' => $expression];
            if (array_key_exists('description', $rawRule) && null !== $rawRule['description']) {
                if (!is_string($rawRule['description']) || strlen($rawRule['description']) > self::MAX_RULE_DESCRIPTION_LENGTH) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.description', sprintf('string with at most %d characters', self::MAX_RULE_DESCRIPTION_LENGTH), $rawRule['description']);
                }
                $rule['description'] = $rawRule['description'];
            }
            $rules[] = $rule;
        }

        return $rules;
    }

    /**
     * @param array<array-key, mixed> $rawProperties
     *
     * @return array<string, array<string, mixed>>
     */
    private function parseProperties(array $rawProperties, string $path, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property definitions in '%s' are nested deeper than the maximum of %d levels.", $path, self::MAX_DEPTH));
        }
        if (count($rawProperties) > self::MAX_PROPERTIES_PER_LEVEL) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s' defines %d properties, the maximum is %d.", $path, count($rawProperties), self::MAX_PROPERTIES_PER_LEVEL));
        }
        $properties = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawProperties as $name => $rawDefinition) {
            $name = (string) $name;
            if (1 !== preg_match(self::PROPERTY_NAME_REGEX, $name) || in_array($name, self::RESERVED_PROPERTY_NAMES, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property name '%s' in '%s' is invalid, names start with a letter, contain letters, digits, underscores and dashes, are at most 128 characters long and must not be one of %s.", $name, $path, implode(', ', self::RESERVED_PROPERTY_NAMES)));
            }
            $properties[$name] = $this->parseProperty($rawDefinition, sprintf('%s.%s', $path, $name), $depth);
        }

        return $properties;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseProperty(mixed $rawDefinition, string $path, int $depth): array
    {
        if (!is_array($rawDefinition) || array_is_list($rawDefinition) && [] !== $rawDefinition) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the property type', $rawDefinition);
        }
        $this->assertOnlyKnownKeys($rawDefinition, self::PROPERTY_KEYS, $path);
        $type = is_string($rawDefinition['type'] ?? null) ? SchemaPropertyType::tryFrom($rawDefinition['type']) : null;
        if (null === $type) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.type', sprintf('one of %s', implode(', ', array_map(static fn (SchemaPropertyType $case): string => $case->value, SchemaPropertyType::cases()))), $rawDefinition['type'] ?? null);
        }
        $definition = [
            'type' => $type->value,
            'required' => $this->parseBool($rawDefinition, 'required', $path),
            'nullable' => $this->parseBool($rawDefinition, 'nullable', $path),
        ];

        if (array_key_exists('properties', $rawDefinition)) {
            if (SchemaPropertyType::OBJECT !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.properties' is only allowed for the type object.", $path));
            }
            if (!is_array($rawDefinition['properties'])) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.properties', 'object which maps property names to their definition', $rawDefinition['properties']);
            }
            $nested = $this->parseProperties($rawDefinition['properties'], $path.'.properties', $depth + 1);
            if ([] !== $nested) {
                $definition['properties'] = $nested;
            }
        }
        if (array_key_exists('items', $rawDefinition)) {
            if (SchemaPropertyType::LIST !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.items' is only allowed for the type list.", $path));
            }
            if ($depth + 1 > self::MAX_DEPTH) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property definitions in '%s' are nested deeper than the maximum of %d levels.", $path, self::MAX_DEPTH));
            }
            if (is_array($rawDefinition['items']) && 'vector' === ($rawDefinition['items']['type'] ?? null)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.items' must not be a vector, define the vector as a property instead.", $path));
            }
            $definition['items'] = $this->parseProperty($rawDefinition['items'], $path.'.items', $depth + 1);
            // the elements of a list are neither optional nor can they be removed individually
            unset($definition['items']['required']);
        }

        if (SchemaPropertyType::VECTOR === $type) {
            $definition = [...$definition, ...$this->parseVector($rawDefinition, $path)];
        } else {
            foreach (self::VECTOR_KEYS as $key) {
                if (array_key_exists($key, $rawDefinition)) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.%s' is only allowed for the type vector.", $path, $key));
                }
            }
        }
        if (array_key_exists('elasticsearch', $rawDefinition)) {
            $definition['elasticsearch'] = $this->elasticsearchPropertySettingsParser->parse($rawDefinition['elasticsearch'], $type, $path.'.elasticsearch');
        }

        return $definition;
    }

    /**
     * @param array<array-key, mixed> $rawDefinition
     *
     * @return array<string, mixed>
     */
    private function parseVector(array $rawDefinition, string $path): array
    {
        $dimensions = $rawDefinition['dimensions'] ?? null;
        if (!is_int($dimensions) || $dimensions < 1 || $dimensions > self::MAX_VECTOR_DIMENSIONS) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.dimensions', sprintf('integer between 1 and %d, the number of dimensions of the vector', self::MAX_VECTOR_DIMENSIONS), $dimensions);
        }
        $elementType = $rawDefinition['elementType'] ?? 'float';
        if (!is_string($elementType) || !in_array($elementType, self::VECTOR_ELEMENT_TYPES, true)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.elementType', sprintf('one of %s', implode(', ', self::VECTOR_ELEMENT_TYPES)), $elementType);
        }
        if ('bit' === $elementType && 0 !== $dimensions % 8) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.dimensions' must be a multiple of 8 for the element type bit.", $path));
        }
        $similarity = $rawDefinition['similarity'] ?? ('bit' === $elementType ? 'l2_norm' : 'cosine');
        $allowedSimilarities = 'bit' === $elementType ? ['l2_norm'] : self::VECTOR_SIMILARITIES;
        if (!is_string($similarity) || !in_array($similarity, $allowedSimilarities, true)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.similarity', sprintf('one of %s', implode(', ', $allowedSimilarities)), $similarity);
        }
        $indexed = $rawDefinition['indexed'] ?? true;
        if (!is_bool($indexed)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.indexed', 'boolean', $indexed);
        }

        return ['dimensions' => $dimensions, 'elementType' => $elementType, 'similarity' => $similarity, 'indexed' => $indexed];
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private function parseBool(array $definition, string $key, string $path): bool
    {
        if (!array_key_exists($key, $definition)) {
            return false;
        }
        if (!is_bool($definition[$key])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('%s.%s', $path, $key), 'boolean', $definition[$key]);
        }

        return $definition[$key];
    }

    /**
     * @return array<string, mixed>|null null if no file settings are defined
     */
    private function parseFiles(mixed $rawFiles): ?array
    {
        if (!is_array($rawFiles) || ([] !== $rawFiles && array_is_list($rawFiles))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('files', 'object with the optional properties enabled, maxSize and mimeTypes', $rawFiles);
        }
        $this->assertOnlyKnownKeys($rawFiles, self::FILES_KEYS, 'files');
        $files = [];
        if (array_key_exists('enabled', $rawFiles)) {
            if (!is_bool($rawFiles['enabled'])) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('files.enabled', 'boolean', $rawFiles['enabled']);
            }
            $files['enabled'] = $rawFiles['enabled'];
        }
        if (array_key_exists('maxSize', $rawFiles)) {
            if (!is_int($rawFiles['maxSize']) || $rawFiles['maxSize'] < 1) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('files.maxSize', 'positive integer, the maximum file size in bytes', $rawFiles['maxSize']);
            }
            $files['maxSize'] = $rawFiles['maxSize'];
        }
        if (array_key_exists('mimeTypes', $rawFiles)) {
            $mimeTypes = $rawFiles['mimeTypes'];
            if (!is_array($mimeTypes) || !array_is_list($mimeTypes) || count($mimeTypes) > self::MAX_MIME_TYPES) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('files.mimeTypes', sprintf('list of at most %d mime types, e.g. image/png or image/*', self::MAX_MIME_TYPES), $mimeTypes);
            }
            $normalized = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($mimeTypes as $mimeType) {
                if (!is_string($mimeType) || 1 !== preg_match(self::MIME_TYPE_REGEX, $mimeType)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate('files.mimeTypes', 'list of mime types, e.g. image/png or image/*', $mimeType);
                }
                $normalized[] = strtolower($mimeType);
            }
            $files['mimeTypes'] = array_values(array_unique($normalized));
        }

        return [] === $files ? null : $files;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $knownKeys
     */
    private function assertOnlyKnownKeys(array $data, array $knownKeys, string $path): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array((string) $key, $knownKeys, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unknown property '%s'%s, supported properties are: %s.", (string) $key, '' === $path ? '' : sprintf(" in '%s'", $path), implode(', ', $knownKeys)));
            }
        }
    }
}
