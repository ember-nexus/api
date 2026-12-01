<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\Schema\SchemaPropertyType;

/**
 * Validates the optional raw Elasticsearch mapping of a property, i.e. `elasticsearch: {type: "keyword", ...}`.
 *
 * Only an allow list of simple field types and parameters is accepted. Everything else is rejected, in particular the
 * field types and parameters which move logic or unbounded work into the search index:
 *
 * - `join` (parent/child relations), `nested`, `flattened`, `percolator` (stored queries), `rank_feature(s)`,
 *   `aggregate_metric_double`, `alias`, `runtime`, ...
 * - parameters which contain scripts, custom analyzers, `copy_to`, `fields` (multi-fields), `_source` handling and
 *   `meta`.
 *
 * The raw type has to fit the generic `type` of the property, see {@see self::getCompatibleTypes()}.
 *
 * @psalm-suppress TypeDoesNotContainType
 * @psalm-suppress NoValue
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
 */
class ElasticsearchPropertySettingsParser
{
    /**
     * @var array<string, list<string>> Elasticsearch field type => allowed parameters
     */
    public const array PARAMETERS_BY_TYPE = [
        'boolean' => ['index', 'doc_values'],
        'keyword' => ['index', 'doc_values', 'ignore_above'],
        'ip' => ['index', 'doc_values'],
        'text' => ['index', 'analyzer', 'search_analyzer'],
        'date' => ['index', 'doc_values', 'format', 'ignore_malformed'],
        'long' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'integer' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'short' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'byte' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'double' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'float' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'half_float' => ['index', 'doc_values', 'coerce', 'ignore_malformed'],
        'scaled_float' => ['index', 'doc_values', 'coerce', 'ignore_malformed', 'scaling_factor'],
    ];

    /** field types which are known to be dangerous, only used for a helpful error message */
    public const array DANGEROUS_TYPES = [
        'join', 'nested', 'flattened', 'percolator', 'rank_feature', 'rank_features', 'aggregate_metric_double',
        'alias', 'runtime', 'object', 'dense_vector', 'sparse_vector', 'semantic_text', 'wildcard', 'binary',
    ];

    public const array ANALYZERS = [
        'standard', 'simple', 'whitespace', 'stop', 'keyword', 'english', 'german', 'french', 'spanish', 'italian',
        'dutch', 'portuguese', 'russian',
    ];

    public const array DATE_FORMATS = ['strict_date_optional_time', 'strict_date_optional_time_nanos', 'epoch_millis', 'epoch_second'];

    public const int MAX_IGNORE_ABOVE = 32766;

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * The Elasticsearch field types which fit a generic property type, empty if raw settings do not exist for it.
     *
     * @return list<string>
     */
    public static function getCompatibleTypes(SchemaPropertyType $type): array
    {
        return match ($type) {
            SchemaPropertyType::BOOLEAN => ['boolean'],
            SchemaPropertyType::INTEGER => ['long', 'integer', 'short', 'byte'],
            SchemaPropertyType::NUMBER => ['double', 'float', 'half_float', 'scaled_float'],
            SchemaPropertyType::STRING => ['text', 'keyword'],
            SchemaPropertyType::DATETIME => ['date'],
            SchemaPropertyType::ELEMENT_ID, SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON, SchemaPropertyType::OBJECT, SchemaPropertyType::LIST, SchemaPropertyType::VECTOR => [],
        };
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Client400BadContentException
     */
    public function parse(mixed $raw, SchemaPropertyType $genericType, string $path): array
    {
        if (!is_array($raw) || [] === $raw || array_is_list($raw)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'object with the property type, e.g. {"type": "keyword"}', $raw);
        }
        $compatible = self::getCompatibleTypes($genericType);
        if ([] === $compatible) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s' is not allowed for the type %s, raw Elasticsearch settings exist for the types %s.", $path, $genericType->value, implode(', ', array_map(static fn (SchemaPropertyType $case): string => $case->value, array_filter(SchemaPropertyType::cases(), static fn (SchemaPropertyType $case): bool => [] !== self::getCompatibleTypes($case))))));
        }
        $type = $raw['type'] ?? null;
        if (!is_string($type) || !in_array($type, array_keys(self::PARAMETERS_BY_TYPE), true)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.type' must be one of %s%s.", $path, implode(', ', array_keys(self::PARAMETERS_BY_TYPE)), is_string($type) && in_array($type, self::DANGEROUS_TYPES, true) ? sprintf(", the Elasticsearch type '%s' is not available in schemas", $type) : ''));
        }
        if (!in_array($type, $compatible, true)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The Elasticsearch type '%s' does not fit the property type %s, use one of %s.", $type, $genericType->value, implode(', ', $compatible)));
        }
        $allowed = self::PARAMETERS_BY_TYPE[$type];
        $settings = ['type' => $type];
        /** @psalm-suppress MixedAssignment */
        foreach ($raw as $key => $value) {
            $key = (string) $key;
            if ('type' === $key) {
                continue;
            }
            if (!in_array($key, $allowed, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The parameter '%s' of '%s' is not available for the Elasticsearch type '%s', available parameters: %s.", $key, $path, $type, implode(', ', $allowed)));
            }
            $settings[$key] = $this->parseParameter($key, $value, $path.'.'.$key);
        }
        if ('scaled_float' === $type && !array_key_exists('scaling_factor', $settings)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("'%s.scaling_factor' is required for the Elasticsearch type scaled_float.", $path));
        }
        ksort($settings);

        return $settings;
    }

    private function parseParameter(string $key, mixed $value, string $path): mixed
    {
        switch ($key) {
            case 'index':
            case 'doc_values':
            case 'coerce':
            case 'ignore_malformed':
                if (!is_bool($value)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'boolean', $value);
                }

                return $value;
            case 'ignore_above':
                if (!is_int($value) || $value < 1 || $value > self::MAX_IGNORE_ABOVE) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, sprintf('integer between 1 and %d', self::MAX_IGNORE_ABOVE), $value);
                }

                return $value;
            case 'scaling_factor':
                if ((!is_int($value) && !is_float($value)) || $value <= 0 || $value > 1.0e12) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, 'positive number', $value);
                }

                return $value;
            case 'analyzer':
            case 'search_analyzer':
                if (!is_string($value) || !in_array($value, self::ANALYZERS, true)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, sprintf('one of the built-in analyzers: %s', implode(', ', self::ANALYZERS)), $value);
                }

                return $value;
            default: // format
                if (!is_string($value) || !in_array($value, self::DATE_FORMATS, true)) {
                    throw $this->client400BadContentExceptionFactory->createFromTemplate($path, sprintf('one of %s', implode(', ', self::DATE_FORMATS)), $value);
                }

                return $value;
        }
    }
}
