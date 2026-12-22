<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Documentation;

use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function Safe\json_decode;

/**
 * The API documentation describes every value: there are no plain objects or lists, and the body of a JSON response is a
 * named schema, which has its own page. Checks `docs/src/data/swagger.json`, which is generated from the fragments in
 * `docs/src/data/swagger`.
 *
 * This is a meta test: it makes no HTTP request and needs no running services.
 */
#[Small]
class OpenApiSchemaTest extends TestCase
{
    private const string SPECIFICATION = __DIR__.'/../../../docs/src/data/swagger.json';
    private const string REFERENCE_PREFIX = '#/components/schemas/';

    /** @var array<string, mixed> */
    private array $specification = [];

    /** @var list<string> */
    private array $problems = [];

    protected function setUp(): void
    {
        /** @var array<string, mixed> $specification */
        $specification = json_decode(file_get_contents(self::SPECIFICATION), true);
        $this->specification = $specification;
    }

    public function testEverySchemaIsFullyDefined(): void
    {
        foreach ($this->specification['components']['schemas'] as $name => $schema) {
            $this->checkSchema($schema, 'components.schemas.'.$name);
        }
        // parameters, headers, request and response bodies, wherever they are
        $this->findSchemas($this->specification['paths'], 'paths');
        unset($this->specification['components']['schemas']);
        $this->findSchemas($this->specification['components'], 'components');

        $this->assertSame([], $this->problems);
    }

    public function testEveryJsonResponseIsANamedSchema(): void
    {
        $checked = 0;
        foreach ($this->specification['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                foreach ($operation['responses'] ?? [] as $status => $response) {
                    foreach ($response['content'] ?? [] as $contentType => $media) {
                        if (!str_contains($contentType, 'json')) {
                            continue;
                        }
                        ++$checked;
                        $schema = $media['schema'] ?? [];
                        // e.g. one of several error types
                        foreach ($schema['oneOf'] ?? [$schema] as $variant) {
                            if (!isset($variant['$ref'])) {
                                $this->problems[] = sprintf('%s %s %s (%s): move the schema to docs/src/data/swagger/schemas and reference it.', strtoupper($method), $path, $status, $contentType);
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
        $this->assertSame([], $this->problems);
    }

    private function findSchemas(mixed $node, string $location): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            // examples are data, they may contain a key `schema` of their own
            if (in_array($key, ['example', 'examples', 'x-ember-nexus-har-example'], true)) {
                continue;
            }
            if ('schema' === $key) {
                $this->checkSchema($value, $location.'.schema');
                continue;
            }
            $this->findSchemas($value, $location.'.'.$key);
        }
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    private function checkSchema(mixed $schema, string $location): void
    {
        if (!is_array($schema) || [] === $schema) {
            $this->problems[] = $location.': the schema is empty.';

            return;
        }
        if (isset($schema['$ref'])) {
            $name = str_replace(self::REFERENCE_PREFIX, '', $schema['$ref']);
            if (!isset($this->specification['components']['schemas'][$name]) && str_starts_with($schema['$ref'], self::REFERENCE_PREFIX)) {
                $this->problems[] = sprintf('%s: %s does not exist.', $location, $schema['$ref']);
            }

            return;
        }
        $variants = $schema['oneOf'] ?? $schema['anyOf'] ?? $schema['allOf'] ?? null;
        if (null !== $variants) {
            foreach ($variants as $index => $variant) {
                $this->checkSchema($variant, $location.'.'.$index);
            }

            return;
        }
        // `{"not": {}}` forbids the value, e.g. the query of a search step which takes none
        if (array_key_exists('not', $schema) && [] === $schema['not']) {
            return;
        }
        $type = $schema['type'] ?? null;
        if (null === $type) {
            $this->problems[] = $location.': has no type.';

            return;
        }
        if ('array' === $type) {
            $this->checkSchema($schema['items'] ?? null, $location.'.items');
        }
        if ('object' !== $type) {
            return;
        }
        $properties = $schema['properties'] ?? [];
        $additionalProperties = $schema['additionalProperties'] ?? false;
        foreach ($properties as $name => $property) {
            $this->checkSchema($property, $location.'.'.$name);
        }
        if (is_array($additionalProperties)) {
            $this->checkSchema($additionalProperties, $location.'.additionalProperties');

            return;
        }
        // an object with any content is fine if that is said and explained, e.g. the data of an element
        $isExplainedFreeForm = true === $additionalProperties && (isset($schema['description']) || isset($schema['example']));
        if ([] === $properties && !$isExplainedFreeForm) {
            $this->problems[] = $location.': plain object, define its properties, or set additionalProperties and a description.';
        }
    }
}
