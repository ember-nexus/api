<?php

declare(strict_types=1);

namespace App\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\SchemaTypeNameHelper;
use App\Type\Schema\SchemaDefinition;

/**
 * Lets the `data` of `GET /schema/<type>` be written back with `PUT` or `PATCH`: the fields which the API sets itself
 * are accepted in the body and removed before the definition is parsed, as long as they match the stored schema.
 *
 * - `name` has to be the type of the URL and `kind` the kind of the type, otherwise `400`,
 * - `builtIn` has to match the stored schema,
 * - `version` has to be an integer; it is compared with the stored schema by {@see SchemaService::save()} while the
 *   lock of the type is held, a different `version` means that the schema was changed since it was read (`409`),
 * - `createdAt`, `createdBy`, `updatedAt` and `updatedBy` are ignored, `version` already detects outdated reads.
 *
 * For a schema which does not exist yet, only `name` and `kind` are checked, so that a schema can be copied from
 * another instance.
 *
 * The `default` schema only holds the `placement` of all types, every other field is refused for it.
 */
class SchemaReadOnlyFieldService
{
    public const array IGNORED_FIELDS = ['createdAt', 'createdBy', 'updatedAt', 'updatedBy'];

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed> the body without the read-only fields
     *
     * @throws Client400BadContentException
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function withoutReadOnlyFields(array $body, string $type, ?SchemaDefinition $stored): array
    {
        if (array_key_exists('name', $body)) {
            if ($body['name'] !== $type) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("name: the schema is '%s', the name of the type in the URL, the body states '%s'.", $type, is_scalar($body['name']) ? (string) $body['name'] : get_debug_type($body['name'])));
            }
            unset($body['name']);
        }
        if (array_key_exists('kind', $body)) {
            $kind = $stored?->getKind()->value ?? SchemaTypeNameHelper::getKindFromName($type)?->value;
            if (null !== $kind && $body['kind'] !== $kind) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("kind: the type '%s' is a %s, the kind of a schema can not be changed.", $type, $kind));
            }
            unset($body['kind']);
        }
        if (array_key_exists('builtIn', $body)) {
            if (null !== $stored && $body['builtIn'] !== $stored->isBuiltIn()) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("builtIn: the schema of '%s' is %s, this is decided by the API.", $type, $stored->isBuiltIn() ? 'built-in' : 'not built-in'));
            }
            unset($body['builtIn']);
        }
        $this->getExpectedVersion($body);
        unset($body['version']);
        foreach (self::IGNORED_FIELDS as $field) {
            unset($body[$field]);
        }
        if (BuiltInSchemaProvider::DEFAULT_SCHEMA_NAME === $type) {
            $unsupported = array_diff(array_map(strval(...), array_keys($body)), ['placement']);
            if ([] !== $unsupported) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("%s: the 'default' schema only holds the placement of all types, other fields are not supported.", implode(', ', $unsupported)));
            }
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return int|null the version of the schema which the body is based on, null if the body states none
     *
     * @throws Client400BadContentException
     */
    public function getExpectedVersion(array $body): ?int
    {
        if (!array_key_exists('version', $body)) {
            return null;
        }
        if (!is_int($body['version'])) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('version', 'integer, the version of the schema which the change is based on', $body['version']);
        }

        return $body['version'];
    }
}
