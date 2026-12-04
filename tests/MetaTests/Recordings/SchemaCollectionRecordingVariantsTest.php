<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Recordings;

use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function Safe\json_decode;

/**
 * The recording of `GET /schema` is what the documentation shows as an example of a schema, so it has to contain one
 * schema of every major variant: both kinds, all three modes, rules, file settings, indices, placement and the native
 * property types. This catches recordings which were regenerated with names that sort differently, and test setups
 * which lost one of the variants.
 *
 * This is a meta test: it only inspects the recording which is committed to the repository.
 */
class SchemaCollectionRecordingVariantsTest extends TestCase
{
    private const string RECORDING = __DIR__.'/../../Recordings/api-endpoints/schema/get-schema-collection/200-response-body.json';

    /**
     * @return list<array<string, mixed>> the data of the schemas
     */
    private function getSchemas(): array
    {
        /** @var array{nodes: list<array{data: array<string, mixed>}>} $body */
        $body = json_decode(file_get_contents(self::RECORDING), true);

        return array_map(static fn (array $node): array => $node['data'], $body['nodes']);
    }

    /**
     * @param callable(array<string, mixed>): bool $predicate
     */
    private function assertVariantExists(callable $predicate, string $description): void
    {
        $this->assertNotEmpty(array_filter($this->getSchemas(), $predicate), sprintf('The recording of GET /schema has no schema with %s.', $description));
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function getPropertyTypes(array $schema): array
    {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        return array_values(array_map(static fn (array $definition): string => (string) ($definition['type'] ?? ''), $properties));
    }

    public function testKindsAndModesAreCovered(): void
    {
        $this->assertVariantExists(static fn (array $schema): bool => 'node' === $schema['kind'], 'the kind node');
        $this->assertVariantExists(static fn (array $schema): bool => 'relation' === $schema['kind'], 'the kind relation');
        foreach (['auto', 'partial', 'strict'] as $mode) {
            $this->assertVariantExists(static fn (array $schema): bool => $mode === $schema['mode'], sprintf('the mode %s', $mode));
        }
    }

    public function testSettingsAreCovered(): void
    {
        $this->assertVariantExists(static fn (array $schema): bool => [] !== ($schema['rules'] ?? []), 'rules');
        $this->assertVariantExists(static fn (array $schema): bool => is_array($schema['files'] ?? null), 'file settings');
        $this->assertVariantExists(static fn (array $schema): bool => is_array($schema['placement'] ?? null), 'a placement');
        $this->assertVariantExists(static fn (array $schema): bool => [] !== array_filter((array) ($schema['properties'] ?? []), static fn (mixed $definition): bool => is_array($definition) && array_key_exists('index', $definition)), 'indices');
        $this->assertVariantExists(static fn (array $schema): bool => [] !== array_filter((array) ($schema['properties'] ?? []), static fn (mixed $definition): bool => is_array($definition) && array_key_exists('storage', $definition)), 'a property with its own storage');
    }

    public function testPropertyTypesAreCovered(): void
    {
        foreach (['boolean', 'integer', 'number', 'string', 'list', 'object', 'vector', 'point'] as $type) {
            $this->assertVariantExists(static fn (array $schema): bool => in_array($type, self::getPropertyTypes($schema), true), sprintf('a property of the type %s', $type));
        }
    }
}
