<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Exception\NfcKeyCollisionException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\NfcHelper;
use App\Helper\SchemaIndexHelper;
use App\Type\Schema\PropertyRole;
use App\Type\Schema\PropertyVisibility;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;
use EmberNexusBundle\Service\EmberNexusConfiguration;

use function Safe\preg_match;

/**
 * Validates and normalizes the schema definition of a request body, i.e. `mode`, `properties`, `files`, `rules`,
 * `placement` and `indices`.
 *
 * Every property definition is normalized to contain `type` and `required` (list items: `type` and `nullable`), so that two definitions can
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
    public const int MAX_MIME_TYPES = 128;
    public const string PROPERTY_NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_\-]{0,127}$/D';
    public const string MIME_TYPE_REGEX = '/^(?:\*|[a-z0-9][a-z0-9!#$&^_.+\-]*)\/(?:\*|[a-z0-9][a-z0-9!#$&^_.+\-]*)$/Di';
    public const array RESERVED_PROPERTY_NAMES = ['id', 'type', 'start', 'end', 'file'];

    private const array DEFINITION_KEYS = ['mode', 'properties', 'files', 'rules', 'placement', 'indices'];

    /** greater than 0 while the definition of further properties (`additionalProperties`) is parsed, they have no names */
    private int $additionalPropertiesDepth = 0;
    public const string RULE_NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_\-]{0,63}$/D';
    public const int MAX_RULE_DESCRIPTION_LENGTH = 512;
    private const array PROPERTY_KEYS = ['type', 'required', 'properties', 'additionalProperties', 'items', 'dimensions', 'elementType', 'similarity', 'embedding', 'index', 'elasticsearch', 'neo4j', 'storage', 'search', 'visibility', 'maxLength', 'enum'];
    /** the raw index types of Neo4j, with the number of properties they can cover */
    public const array NEO4J_RAW_INDEX_TYPES = ['range' => PHP_INT_MAX, 'text' => 1, 'point' => 1, 'fulltext' => PHP_INT_MAX];
    public const string RAW_INDEX_NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/D';
    private const array VECTOR_KEYS = ['dimensions', 'elementType', 'similarity', 'embedding'];
    private const array EMBEDDING_KEYS = ['provider', 'source'];
    public const array VECTOR_ELEMENT_TYPES = ['float', 'byte', 'bit'];
    public const array VECTOR_SIMILARITIES = ['cosine', 'dot_product', 'l2_norm', 'max_inner_product'];
    private const array INDEX_TARGETS = [Neo4jMigrationPlanner::TARGET, MongoMigrationPlanner::TARGET, ElasticsearchMigrationPlanner::TARGET];
    private const array FILES_KEYS = ['enabled', 'maxSize', 'mimeTypes'];

    public function __construct(
        private ElasticsearchPropertySettingsParser $elasticsearchPropertySettingsParser,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private EmbeddedExpressionService $embeddedExpressionService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array{mode: SchemaMode, properties: array<string, array<string, mixed>>, files: array<string, mixed>|null, rules: list<array<string, string>>, placement: array<string, mixed>|null, indices: array<string, mixed>|null}
     *
     * @throws Client400BadContentException
     */
    public function parseDefinition(array $body): array
    {
        // like the values of elements, all text of a definition (enum values, defaults, ...) is stored as NFC
        try {
            $body = NfcHelper::normalizeArray($body);
        } catch (NfcKeyCollisionException $exception) {
            throw $this->client400BadContentExceptionFactory->createFromDetail($exception->getMessage(), $exception);
        }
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

        $placement = array_key_exists('placement', $body) && null !== $body['placement'] ? $this->parsePlacement($body['placement']) : null;

        $indices = array_key_exists('indices', $body) && null !== $body['indices'] ? $this->parseIndices($body['indices'], $properties) : null;

        return ['mode' => $mode, 'properties' => $properties, 'files' => $files, 'rules' => $rules, 'placement' => $placement, 'indices' => $indices];
    }

    /**
     * Raw indices of the databases which span several properties: `{neo4j: [{name, type, properties, options?}]}`.
     *
     * @param array<string, array<string, mixed>> $properties the parsed top-level properties
     *
     * @return array<string, mixed>|null null if there are no indices
     *
     * @throws Client400BadContentException
     */
    private function parseIndices(mixed $raw, array $properties): ?array
    {
        if (!is_array($raw) || ([] !== $raw && array_is_list($raw))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('indices', 'object with the optional property neo4j, a list of raw Neo4j indices', $raw);
        }
        $this->assertOnlyKnownKeys($raw, [Neo4jMigrationPlanner::TARGET], 'indices');
        $rawIndices = $raw[Neo4jMigrationPlanner::TARGET] ?? [];
        if (!is_array($rawIndices) || !array_is_list($rawIndices)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('indices.neo4j', 'list of raw Neo4j indices, each with a name, a type and properties', $rawIndices);
        }
        $indices = [];
        $names = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawIndices as $position => $rawIndex) {
            $path = sprintf('indices.neo4j[%d]', $position);
            if (!is_array($rawIndex) || array_is_list($rawIndex)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the properties name, type, properties and optionally options', $rawIndex);
            }
            $this->assertOnlyKnownKeys($rawIndex, ['name', 'type', 'properties', 'options'], $path);
            $name = $rawIndex['name'] ?? null;
            if (!is_string($name) || 1 !== preg_match(self::RAW_INDEX_NAME_REGEX, $name)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.name', 'string which starts with a letter, contains letters, digits and underscores and is at most 64 characters long', $name);
            }
            if (in_array($name, $names, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("%s.name: the index name '%s' is used more than once.", $path, $name));
            }
            $names[] = $name;
            $rawProperties = $rawIndex['properties'] ?? null;
            if (!is_array($rawProperties) || !array_is_list($rawProperties) || [] === $rawProperties || count($rawProperties) !== count(array_unique(array_filter($rawProperties, 'is_string')))) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.properties', 'non-empty list of distinct names of top-level properties', $rawProperties);
            }
            /** @var list<string> $rawProperties */
            $index = ['name' => $name, ...$this->parseNeo4jRawIndex($rawIndex, $path, $rawProperties, $properties)];
            $indices[] = ['name' => $index['name'], 'type' => $index['type'], 'properties' => $rawProperties, ...(array_key_exists('options', $index) ? ['options' => $index['options']] : [])];
        }

        return [] === $indices ? null : [Neo4jMigrationPlanner::TARGET => $indices];
    }

    /**
     * The type and options of a raw Neo4j index, `{type: range|text|point|fulltext, options?: {indexProvider?, indexConfig?}}`.
     *
     * @param array<array-key, mixed>             $rawIndex
     * @param list<string>                        $propertyNames the properties of the index
     * @param array<string, array<string, mixed>> $properties    the definitions of the top-level properties
     *
     * @return array{type: string, options?: array<string, mixed>}
     *
     * @throws Client400BadContentException
     */
    private function parseNeo4jRawIndex(array $rawIndex, string $path, array $propertyNames, array $properties): array
    {
        $type = $rawIndex['type'] ?? null;
        if (!is_string($type) || !array_key_exists($type, self::NEO4J_RAW_INDEX_TYPES)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.type', sprintf('one of %s', implode(', ', array_keys(self::NEO4J_RAW_INDEX_TYPES))), $type);
        }
        if (count($propertyNames) > self::NEO4J_RAW_INDEX_TYPES[$type]) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': a %s index of Neo4j covers exactly one property.", $path, $type));
        }
        foreach ($propertyNames as $propertyName) {
            $definition = $properties[$propertyName] ?? null;
            if (null === $definition) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the property '%s' is not defined by the schema.", $path, $propertyName));
            }
            $propertyType = SchemaPropertyType::from(is_string($definition['type'] ?? null) ? $definition['type'] : '');
            if (!$propertyType->isStorableIn(StorageBackend::NEO4J) || 'document' === ($definition['storage'] ?? null)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the property '%s' is not stored in Neo4j, Neo4j can not index it.", $path, $propertyName));
            }
            $fits = match ($type) {
                'text', 'fulltext' => SchemaPropertyType::STRING === $propertyType,
                'point' => SchemaPropertyType::POINT === $propertyType,
                default => SchemaPropertyType::VECTOR !== $propertyType,
            };
            if (!$fits) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': a %s index of Neo4j can not index the property '%s' of the type %s.", $path, $type, $propertyName, $propertyType->value));
            }
        }
        $index = ['type' => $type];
        if (array_key_exists('options', $rawIndex) && null !== $rawIndex['options']) {
            $index['options'] = $this->parseNeo4jIndexOptions($rawIndex['options'], $path.'.options');
        }

        return $index;
    }

    /**
     * @param array<array-key, mixed> $rawDefinition
     *
     * @return array{dimensions: int}
     *
     * @throws Client400BadContentException
     */
    private function parseGeoSettings(array $rawDefinition, string $path): array
    {
        $dimensions = $rawDefinition['dimensions'] ?? 2;
        if (!in_array($dimensions, [2, 3], true)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.dimensions', 'integer 2 (longitude, latitude) or 3 (with altitude)', $dimensions);
        }
        foreach (['elementType', 'similarity'] as $key) {
            if (array_key_exists($key, $rawDefinition)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.%s' is only allowed for the type vector.", $path, $key));
            }
        }

        return ['dimensions' => $dimensions];
    }

    /**
     * @param array<string, mixed>    $definition
     * @param array<array-key, mixed> $rawDefinition
     *
     * @return array<string, mixed> the unchanged definition
     *
     * @throws Client400BadContentException
     */
    private function assertNoVectorKeys(array $definition, array $rawDefinition, string $path): array
    {
        foreach (self::VECTOR_KEYS as $key) {
            if (array_key_exists($key, $rawDefinition)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.%s' is only allowed for the type vector.", $path, $key));
            }
        }

        return $definition;
    }

    /**
     * `{indexProvider?: string, indexConfig?: {name: scalar|list<scalar>}}`, as Neo4j accepts them in `OPTIONS`.
     *
     * @return array<string, mixed>
     *
     * @throws Client400BadContentException
     */
    private function parseNeo4jIndexOptions(mixed $raw, string $path): array
    {
        if (!is_array($raw) || ([] !== $raw && array_is_list($raw))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the optional properties indexProvider and indexConfig', $raw);
        }
        $this->assertOnlyKnownKeys($raw, ['indexProvider', 'indexConfig'], $path);
        $options = [];
        if (array_key_exists('indexProvider', $raw)) {
            if (!is_string($raw['indexProvider']) || 1 !== preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $raw['indexProvider'])) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.indexProvider', 'name of an index provider, e.g. range-1.0', $raw['indexProvider']);
            }
            $options['indexProvider'] = $raw['indexProvider'];
        }
        if (array_key_exists('indexConfig', $raw)) {
            $config = $raw['indexConfig'];
            if (!is_array($config) || ([] !== $config && array_is_list($config))) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.indexConfig', 'object which maps settings, e.g. fulltext.analyzer, to values', $config);
            }
            /** @psalm-suppress MixedAssignment */
            foreach ($config as $key => $value) {
                $values = is_array($value) && array_is_list($value) ? $value : [$value];
                foreach ($values as $item) {
                    if (!is_string($item) && !is_int($item) && !is_float($item) && !is_bool($item)) {
                        throw $this->client400BadContentExceptionFactory->createFromTemplate(sprintf('%s.indexConfig.%s', $path, (string) $key), 'string, number, boolean or a list of them', $value);
                    }
                }
                if (1 !== preg_match('/^[A-Za-z0-9_.\-]{1,128}$/D', (string) $key)) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.indexConfig': the setting '%s' is not a valid name.", $path, (string) $key));
                }
            }
            $options['indexConfig'] = $config;
        }

        return $options;
    }

    /**
     * The placement settings of a type: which database stores the properties of a role, and whether the properties of
     * the type are part of the search documents.
     *
     * @return array<string, mixed>|null null if the settings do not change anything
     *
     * @throws Client400BadContentException
     */
    private function parsePlacement(mixed $raw): ?array
    {
        if (!is_array($raw) || ([] !== $raw && array_is_list($raw))) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('placement', 'object with the optional properties roles and search', $raw);
        }
        $this->assertOnlyKnownKeys($raw, ['roles', 'search'], 'placement');
        $placement = [];
        if (array_key_exists('roles', $raw)) {
            $rawRoles = $raw['roles'];
            if (!is_array($rawRoles) || ([] !== $rawRoles && array_is_list($rawRoles))) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('placement.roles', sprintf('object which maps the roles (%s) to a database', implode(', ', array_map(static fn (PropertyRole $role): string => $role->value, PropertyRole::cases()))), $rawRoles);
            }
            $roles = [];
            /** @psalm-suppress MixedAssignment */
            foreach ($rawRoles as $rawRole => $rawBackend) {
                $role = PropertyRole::tryFrom((string) $rawRole);
                if (null === $role) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'placement.roles.%s' is not a role, the roles are %s.", (string) $rawRole, implode(', ', array_map(static fn (PropertyRole $case): string => $case->value, PropertyRole::cases()))));
                }
                $backend = $this->parseStorageName($rawBackend, 'placement.roles.'.$role->value);
                if (!$role->isSupportedBy($backend)) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'placement.roles.%s': %s can not store properties of the role %s%s.", $role->value, $backend->getRoleName(), $role->value, PropertyRole::GEO === $role ? ', graph only stores points, set the storage of point properties instead' : ''));
                }
                $roles[$role->value] = $backend->getRoleName();
            }
            ksort($roles);
            if ([] !== $roles) {
                $placement['roles'] = $roles;
            }
        }
        if (array_key_exists('search', $raw)) {
            if (!is_bool($raw['search'])) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('placement.search', 'boolean', $raw['search']);
            }
            $placement['search'] = $raw['search'];
        }

        return [] === $placement ? null : $placement;
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseRules(mixed $rawRules): array
    {
        $maxRules = $this->emberNexusConfiguration->getSchemaMaxRules();
        if (!is_array($rawRules) || !array_is_list($rawRules) || count($rawRules) > $maxRules) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('rules', sprintf('list of at most %d rules, each with a name and an expression', $maxRules), $rawRules);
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
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("%s.name: the rule name '%s' is used more than once.", $path, $name));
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
        $errors = $this->embeddedExpressionService->findCompileErrors(array_map(static fn (array $rule): string => $rule['expression'], $rules));
        foreach ($errors as $index => $error) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("rules[%d].expression: the expression of the rule '%s' does not compile: %s", $index, $rules[$index]['name'], $error));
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
        $properties = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawProperties as $name => $rawDefinition) {
            $name = (string) $name;
            if (1 !== preg_match(self::PROPERTY_NAME_REGEX, $name) || in_array($name, self::RESERVED_PROPERTY_NAMES, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('%s.%s: the property name is invalid, names start with a letter, contain letters, digits, underscores and dashes, are at most 128 characters long and must not be one of %s.', $path, $name, implode(', ', self::RESERVED_PROPERTY_NAMES)));
            }
            if (1 === $depth) {
                $this->assertDefaultPropertyIsNotRedefined($name, $rawDefinition);
            }
            $properties[$name] = $this->parseProperty($rawDefinition, sprintf('%s.%s', $path, $name), $depth);
        }

        return $properties;
    }

    /**
     * The properties which the API sets on every element have a fixed definition, only an index can be added to them.
     * Checked before the settings themselves, so that the reason is named instead of e.g. a setting of another type.
     */
    private function assertDefaultPropertyIsNotRedefined(string $name, mixed $rawDefinition): void
    {
        $default = BuiltInSchemaProvider::DEFAULT_PROPERTIES[$name] ?? null;
        if (null === $default || !is_array($rawDefinition)) {
            return;
        }
        /** @psalm-suppress MixedAssignment */
        foreach ($rawDefinition as $key => $value) {
            if ('index' === $key || (array_key_exists($key, $default) && $default[$key] === $value)) {
                continue;
            }
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("properties.%s: the property is set by the API on every element, it is defined as %s and can't be changed. Only an index can be added to it.", $name, json_encode($default, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseProperty(mixed $rawDefinition, string $path, int $depth, bool $isListItem = false): array
    {
        if (!is_array($rawDefinition) || array_is_list($rawDefinition) && [] !== $rawDefinition) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the property type', $rawDefinition);
        }
        $this->assertOnlyKnownKeys($rawDefinition, $isListItem ? [...self::PROPERTY_KEYS, 'nullable'] : self::PROPERTY_KEYS, $path);
        $type = is_string($rawDefinition['type'] ?? null) ? SchemaPropertyType::tryFrom($rawDefinition['type']) : null;
        if (null === $type) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.type', sprintf('one of %s', implode(', ', array_map(static fn (SchemaPropertyType $case): string => $case->value, SchemaPropertyType::cases()))), $rawDefinition['type'] ?? null);
        }
        $definition = [
            'type' => $type->value,
            'required' => $this->parseBool($rawDefinition, 'required', $path),
        ];
        if ($isListItem) {
            $definition['nullable'] = $this->parseBool($rawDefinition, 'nullable', $path);
        }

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
        if (array_key_exists('additionalProperties', $rawDefinition)) {
            if (SchemaPropertyType::OBJECT !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.additionalProperties' is only allowed for the type object.", $path));
            }
            // an explicit `true` is kept: it is the default except in `strict` schemas, where it allows further properties
            $definition['additionalProperties'] = $this->parseAdditionalProperties($rawDefinition['additionalProperties'], $path.'.additionalProperties', $depth);
        }
        if (array_key_exists('items', $rawDefinition)) {
            if (SchemaPropertyType::LIST !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.items' is only allowed for the type list.", $path));
            }
            if (is_array($rawDefinition['items']) && 'vector' === ($rawDefinition['items']['type'] ?? null)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.items' must not be a vector, define the vector as a property instead.", $path));
            }
            $definition['items'] = $this->parseProperty($rawDefinition['items'], $path.'.items', $depth + 1, true);
            // the elements of a list are neither optional nor can they be removed individually
            unset($definition['items']['required']);
        }

        if (array_key_exists('maxLength', $rawDefinition)) {
            if (SchemaPropertyType::STRING !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.maxLength' is only allowed for the type string.", $path));
            }
            if (!is_int($rawDefinition['maxLength']) || $rawDefinition['maxLength'] < 1) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.maxLength', 'positive integer, the maximum number of characters', $rawDefinition['maxLength']);
            }
            $definition['maxLength'] = $rawDefinition['maxLength'];
        }
        if (array_key_exists('enum', $rawDefinition)) {
            $definition['enum'] = $this->parseEnum($rawDefinition['enum'], $type, $definition, $path);
        }
        $definition = match ($type) {
            SchemaPropertyType::VECTOR => [...$definition, ...$this->parseVector($rawDefinition, $path, $depth)],
            SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => [...$definition, ...$this->parseGeoSettings($rawDefinition, $path)],
            SchemaPropertyType::BOOLEAN, SchemaPropertyType::INTEGER, SchemaPropertyType::NUMBER, SchemaPropertyType::STRING, SchemaPropertyType::DATETIME, SchemaPropertyType::ELEMENT_ID, SchemaPropertyType::OBJECT, SchemaPropertyType::LIST => $this->assertNoVectorKeys($definition, $rawDefinition, $path),
        };
        if (array_key_exists('storage', $rawDefinition) || array_key_exists('search', $rawDefinition)) {
            $definition = [...$definition, ...$this->parsePropertyPlacement($rawDefinition, $type, $path, $depth)];
        }
        if (SchemaPropertyType::STRING === $type && 'graph' === ($definition['storage'] ?? null) && is_int($definition['maxLength'] ?? null) && $definition['maxLength'] > StorageLayout::LONG_STRING_LENGTH) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.maxLength': strings which are stored in graph are limited to %d characters, longer strings are stored in document.", $path, StorageLayout::LONG_STRING_LENGTH));
        }
        $visibility = $this->parseVisibility($rawDefinition, $type, $path, $depth);
        if (null !== $visibility) {
            $definition['visibility'] = $visibility->value;
        }
        if (array_key_exists('index', $rawDefinition)) {
            if ($this->additionalPropertiesDepth > 0) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.index': further properties have no names, they can not be indexed. Define the property instead.", $path));
            }
            $definition['index'] = $this->parseIndex($rawDefinition['index'], $type, $path.'.index', $depth, $this->getStorage($definition));
        }
        if (array_key_exists('elasticsearch', $rawDefinition)) {
            $definition['elasticsearch'] = $this->elasticsearchPropertySettingsParser->parse($rawDefinition['elasticsearch'], $type, $path.'.elasticsearch');
        }
        if (array_key_exists('neo4j', $rawDefinition)) {
            if ($depth > 1) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.neo4j': raw Neo4j indices are only available for properties at the top level of the schema.", $path));
            }
            $rawIndex = $rawDefinition['neo4j'];
            if (!is_array($rawIndex) || array_is_list($rawIndex)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.neo4j', 'object with the property type and optionally options, a raw Neo4j index of the property', $rawIndex);
            }
            $this->assertOnlyKnownKeys($rawIndex, ['type', 'options'], $path.'.neo4j');
            $name = substr($path, strlen('properties.'));
            $definition['neo4j'] = $this->parseNeo4jRawIndex($rawIndex, $path.'.neo4j', [$name], [$name => $definition]);
        }

        return $definition;
    }

    /**
     * The allowed values of a string, a non-empty list of distinct strings which respect `maxLength`.
     *
     * @param array<string, mixed> $definition the definition parsed so far
     *
     * @return list<string>
     *
     * @throws Client400BadContentException
     */
    private function parseEnum(mixed $raw, SchemaPropertyType $type, array $definition, string $path): array
    {
        if (SchemaPropertyType::STRING !== $type) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.enum' is only allowed for the type string.", $path));
        }
        $maxLength = array_key_exists('maxLength', $definition) && is_int($definition['maxLength']) ? $definition['maxLength'] : null;
        if (!is_array($raw) || [] === $raw || !array_is_list($raw)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.enum', 'non-empty list of the allowed strings', $raw);
        }
        foreach ($raw as $value) {
            if (!is_string($value) || (null !== $maxLength && mb_strlen($value) > $maxLength)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.enum', null === $maxLength ? 'list of strings' : sprintf('list of strings with at most %d characters', $maxLength), $value);
            }
        }
        /** @var list<string> $raw */
        if (count(array_unique($raw)) !== count($raw)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.enum' contains a value more than once.", $path));
        }

        return $raw;
    }

    /**
     * `storage` (the database which stores the value) and `search` (whether the value is part of the search documents)
     * of a property at the top level.
     *
     * @param array<array-key, mixed> $rawDefinition
     *
     * @return array<string, mixed>
     *
     * @throws Client400BadContentException
     */
    private function parsePropertyPlacement(array $rawDefinition, SchemaPropertyType $type, string $path, int $depth): array
    {
        if ($depth > 1) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': storage and search can only be set for properties at the top level of the schema.", $path));
        }
        $settings = [];
        $backend = null;
        if (array_key_exists('storage', $rawDefinition)) {
            $backend = $this->parseStorageName($rawDefinition['storage'], $path.'.storage');
            if (!$type->isStorableIn($backend)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.storage': %s can not store properties of the type %s%s.", $path, $backend->getRoleName(), $type->value, $type->isGeo() ? ', graph only stores points' : ''));
            }
            $settings['storage'] = $backend->getRoleName();
        }
        if (array_key_exists('search', $rawDefinition)) {
            if (!is_bool($rawDefinition['search'])) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.search', 'boolean', $rawDefinition['search']);
            }
            $settings['search'] = $rawDefinition['search'];
        }

        return $settings;
    }

    /**
     * `visibility` of a property at the top level. Only values which differ from the default of the type are part of the
     * normalized definition: the default is `public`, `hidden` for vectors, which therefore always state it.
     * `internal` is syntactically valid, the schema service only lets the built-in schemas use it.
     *
     * @param array<array-key, mixed> $rawDefinition
     *
     * @throws Client400BadContentException
     */
    private function parseVisibility(array $rawDefinition, SchemaPropertyType $type, string $path, int $depth): ?PropertyVisibility
    {
        $default = SchemaPropertyType::VECTOR === $type ? PropertyVisibility::HIDDEN : PropertyVisibility::PUBLIC;
        if (!array_key_exists('visibility', $rawDefinition)) {
            return SchemaPropertyType::VECTOR === $type && $depth <= 1 ? $default : null;
        }
        if ($depth > 1) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.visibility' can only be set for properties at the top level of the schema.", $path));
        }
        $visibility = is_string($rawDefinition['visibility']) ? PropertyVisibility::tryFrom($rawDefinition['visibility']) : null;
        if (null === $visibility) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.visibility', sprintf('one of %s', implode(', ', array_map(static fn (PropertyVisibility $case): string => $case->value, PropertyVisibility::cases()))), $rawDefinition['visibility']);
        }

        return $visibility === $default && SchemaPropertyType::VECTOR !== $type ? null : $visibility;
    }

    /**
     * `true` (default) allows any further properties, `false` rejects them and a definition requires them to be of
     * this type.
     *
     * @return bool|array<string, mixed>
     *
     * @throws Client400BadContentException
     */
    private function parseAdditionalProperties(mixed $raw, string $path, int $depth): bool|array
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_array($raw) && in_array($raw['type'] ?? null, [SchemaPropertyType::OBJECT->value, SchemaPropertyType::VECTOR->value], true)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s' must not be an object or a vector, define the properties of the object instead.", $path));
        }
        ++$this->additionalPropertiesDepth;
        try {
            $definition = $this->parseProperty($raw, $path, $depth + 1);
        } finally {
            --$this->additionalPropertiesDepth;
        }
        // further properties are neither optional nor can they be removed individually
        unset($definition['required']);

        return $definition;
    }

    /**
     * @param array<array-key, mixed> $rawDefinition
     *
     * @return array<string, mixed>
     */
    private function parseVector(array $rawDefinition, string $path, int $depth): array
    {
        $embedding = array_key_exists('embedding', $rawDefinition) ? $this->parseEmbedding($rawDefinition['embedding'], $path.'.embedding', $depth) : null;
        if (null !== $embedding) {
            $this->assertVectorFitsEmbeddingProvider($rawDefinition, $embedding['provider'], $path);
            if (!array_key_exists('dimensions', $rawDefinition)) {
                $rawDefinition['dimensions'] = $this->emberNexusConfiguration->getEmbeddingProvider($embedding['provider'])?->dimensions;
            }
        }
        /** @psalm-suppress MixedAssignment */
        $dimensions = $rawDefinition['dimensions'] ?? null;
        // the databases have their own limits, e.g. 4096 dimensions for the vector indices of Neo4j and Elasticsearch
        if (!is_int($dimensions) || $dimensions < 1) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.dimensions', 'positive integer, the number of dimensions of the vector', $dimensions);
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

        $vector = ['dimensions' => $dimensions, 'elementType' => $elementType, 'similarity' => $similarity];
        if (null !== $embedding) {
            $vector['embedding'] = $embedding;
        }

        return $vector;
    }

    /**
     * `embedding` lets the API calculate the vector from a text: `provider` names one of the configured embedding
     * providers, `source` is an Expr expression which returns the text. The expression only sees the element itself
     * (`elementType` and `document`), so the vector only has to be calculated again when the element changes.
     *
     * @return array{provider: string, source: string}
     *
     * @throws Client400BadContentException
     */
    private function parseEmbedding(mixed $raw, string $path, int $depth): array
    {
        if ($depth > 1) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': embeddings are only available for vectors at the top level of the schema.", $path));
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the properties provider and source', $raw);
        }
        $this->assertOnlyKnownKeys($raw, self::EMBEDDING_KEYS, $path);
        $provider = $raw['provider'] ?? null;
        $providers = array_keys($this->emberNexusConfiguration->getEmbeddingProviders());
        if (!is_string($provider) || !in_array($provider, $providers, true)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.provider', [] === $providers ? 'the name of an embedding provider, but this instance has none configured' : sprintf('the name of a configured embedding provider, one of %s', implode(', ', $providers)), $provider);
        }
        $source = $raw['source'] ?? null;
        $maxLength = $this->emberNexusConfiguration->getExpressionMaxLength();
        if (!is_string($source) || '' === trim($source) || strlen($source) > $maxLength) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path.'.source', sprintf('Expr expression of at most %d characters which returns the text of the vector', $maxLength), $source);
        }
        $compileErrors = $this->embeddedExpressionService->findEmbeddingSourceCompileErrors([$source]);
        if ([] !== $compileErrors) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.source' does not compile: %s", $path, implode('; ', $compileErrors)));
        }

        return ['provider' => $provider, 'source' => $source];
    }

    /**
     * The vectors of embedding providers are lists of floats of the number of dimensions of the provider; the index of
     * the property has to match them.
     *
     * @param array<array-key, mixed> $rawDefinition
     *
     * @throws Client400BadContentException
     */
    private function assertVectorFitsEmbeddingProvider(array $rawDefinition, string $providerName, string $path): void
    {
        $provider = $this->emberNexusConfiguration->getEmbeddingProvider($providerName);
        if (null === $provider) {
            return;
        }
        if (array_key_exists('dimensions', $rawDefinition) && $rawDefinition['dimensions'] !== $provider->dimensions) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.dimensions' must be %d, the number of dimensions of the embedding provider '%s'; it can be left out.", $path, $provider->dimensions, $providerName));
        }
        if (array_key_exists('elementType', $rawDefinition) && 'float' !== $rawDefinition['elementType']) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.elementType' must be float, embedding providers return floats; it can be left out.", $path));
        }
    }

    /**
     * @return string|list<string>|array<string, string|list<string>|false>
     *
     * @throws Client400BadContentException
     *
     * @psalm-suppress MixedReturnTypeCoercion
     */
    private function parseIndex(mixed $rawIndex, SchemaPropertyType $type, string $path, int $depth, ?StorageBackend $storage): string|array
    {
        $expected = sprintf('an index intent (%s), a list of intents, or an object which maps the databases (%s) or default to an intent, a list of intents or false', implode(', ', array_map(static fn (SchemaIndexIntent $intent): string => $intent->value, SchemaIndexIntent::cases())), implode(', ', self::INDEX_TARGETS));
        if (is_string($rawIndex) || (is_array($rawIndex) && array_is_list($rawIndex))) {
            $this->parseIntents($rawIndex, $type, $path, $expected);
            /** @var string|list<string> $rawIndex */

            return $rawIndex;
        }
        if (!is_array($rawIndex)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, $expected, $rawIndex);
        }
        $index = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($rawIndex as $key => $value) {
            $key = (string) $key;
            $keyPath = sprintf('%s.%s', $path, $key);
            if (SchemaIndexHelper::DEFAULT_KEY !== $key && !in_array($key, self::INDEX_TARGETS, true)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate($keyPath, $expected, $key);
            }
            if (false === $value) {
                $index[$key] = false;
                continue;
            }
            foreach ($this->parseIntents($value, $type, $keyPath, $expected) as $intent) {
                if (SchemaIndexHelper::DEFAULT_KEY !== $key && !in_array($key, $intent->getTargets(), true)) {
                    throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the database '%s' does not provide an index for the intent '%s', it is provided by %s.", $keyPath, $key, $intent->value, implode(', ', $intent->getTargets())));
                }
                $this->assertDatabaseStoresTheValue($key, $intent, $type, $keyPath, $depth, $storage);
            }
            /** @var string|list<string> $value */
            $index[$key] = $value;
        }

        return $index;
    }

    /**
     * The neutral name of a primary database (`graph` or `document`). The product names are rejected with a hint.
     *
     * @throws Client400BadContentException
     */
    private function parseStorageName(mixed $raw, string $path): StorageBackend
    {
        $backend = is_string($raw) ? StorageBackend::fromRoleName($raw) : null;
        if (null !== $backend) {
            return $backend;
        }
        $product = is_string($raw) ? StorageBackend::tryFrom($raw) : null;
        if (null !== $product) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': schemas name the primary databases by what they store, use '%s' instead of '%s'.", $path, $product->getRoleName(), $product->value));
        }

        throw $this->client400BadContentExceptionFactory->createFromTemplate($path, sprintf('one of %s', implode(', ', StorageBackend::ROLE_NAMES)), $raw);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function getStorage(array $definition): ?StorageBackend
    {
        return array_key_exists('storage', $definition) && is_string($definition['storage']) ? StorageBackend::fromRoleName($definition['storage']) : null;
    }

    /**
     * A database which is named for an index has to store the value: Neo4j only stores top-level properties of its types,
     * MongoDB everything which Neo4j does not store. Elasticsearch has a copy of everything.
     *
     * @throws Client400BadContentException
     */
    private function assertDatabaseStoresTheValue(string $target, SchemaIndexIntent $intent, SchemaPropertyType $type, string $path, int $depth, ?StorageBackend $storage): void
    {
        if (StorageBackend::NEO4J->value === $target) {
            if ($depth > 1) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': Neo4j does not store nested properties, they are stored and indexed in MongoDB.", $path));
            }
            if (StorageBackend::MONGODB === $storage || !$type->isStorableIn(StorageBackend::NEO4J)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the property is not stored in Neo4j.", $path));
            }
            if (SchemaIndexIntent::GEO === $intent && StorageBackend::NEO4J !== $storage) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': Neo4j only indexes points which are stored in Neo4j, set the storage of the property to graph.", $path));
            }
        }
        if (StorageBackend::MONGODB->value === $target && $depth <= 1 && StorageBackend::NEO4J === $storage) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the property is stored in Neo4j, not in MongoDB.", $path));
        }
    }

    /**
     * @return non-empty-list<SchemaIndexIntent>
     *
     * @throws Client400BadContentException
     */
    private function parseIntents(mixed $raw, SchemaPropertyType $type, string $path, string $expected): array
    {
        $values = is_array($raw) ? $raw : [$raw];
        if ([] === $values || !array_is_list($values)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, $expected, $raw);
        }
        $intents = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($values as $position => $value) {
            if (!is_string($value)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate(is_array($raw) ? sprintf('%s[%d]', $path, $position) : $path, $expected, $value);
            }
            $intent = $this->assertIntentFitsProperty($value, $type, $path, $expected);
            if (in_array($intent, $intents, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the intent '%s' is listed more than once.", $path, $intent->value));
            }
            $intents[] = $intent;
        }

        return $intents;
    }

    private function assertIntentFitsProperty(string $rawIntent, SchemaPropertyType $type, string $path, string $expected): SchemaIndexIntent
    {
        $intent = SchemaIndexIntent::tryFrom($rawIntent);
        if (null === $intent) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, $expected, $rawIntent);
        }
        if (!$intent->supportsType($type)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s': the intent '%s' is not available for properties of the type %s.", $path, $intent->value, $type->value));
        }

        return $intent;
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
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('%s: unknown property, supported properties are: %s.', '' === $path ? (string) $key : $path.'.'.(string) $key, implode(', ', $knownKeys)));
            }
        }
    }
}
