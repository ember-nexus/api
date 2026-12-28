<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Service\Schema\BuiltInSchemaProvider;
use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The properties which the API defines are part of every schema and can't be redefined: `created`, `updated`,
 * `createdBy` and `updatedBy` on every type, and the properties of the built-in types. An index can be added.
 */
class DefaultPropertiesTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array BUILT_IN_TYPES = ['User', 'Token', 'Upload', 'Group', 'SavedSearch', 'Schema', 'SchemaRevision', 'Migration'];
    private const array INDEXABLE_TYPES = ['boolean', 'integer', 'number', 'string', 'datetime', 'elementId'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function defaultProperties(): iterable
    {
        foreach (array_keys(BuiltInSchemaProvider::DEFAULT_PROPERTIES) as $name) {
            yield $name => [$name];
        }
    }

    /**
     * @param array<string, mixed> $property
     *
     * @return array<string, mixed>
     */
    private function redefine(array $property): array
    {
        return [
            'type' => 'boolean' === $property['type'] ? 'string' : 'boolean',
            'required' => !($property['required'] ?? false),
        ];
    }

    #[DataProvider('defaultProperties')]
    public function testDefaultPropertiesCanNotBeRedefinedOnUserTypes(string $name): void
    {
        $default = BuiltInSchemaProvider::DEFAULT_PROPERTIES[$name];
        foreach ([$this->newLabel('Default'), $this->newRelationType('DEFAULT')] as $type) {
            $redefinitions = [
                $this->redefine($default),
                [...$default, 'type' => 'boolean' === $default['type'] ? 'string' : 'boolean'],
                [...$default, 'required' => true],
                [...$default, 'maxLength' => 10],
                [...$default, 'enum' => ['a']],
                [...$default, 'search' => false],
            ];
            foreach ($redefinitions as $redefinition) {
                $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => [$name => $redefinition]]);

                $this->assertIsProblemResponse($response, 400);
                $this->assertStringContainsString(sprintf('properties.%s: the property is set by the API', $name), (string) $this->getBody($response)['detail']);
            }
        }
    }

    #[DataProvider('defaultProperties')]
    public function testAnIndexCanBeAddedToDefaultPropertiesOfUserTypes(string $name): void
    {
        $type = $this->newLabel('Default');
        $default = BuiltInSchemaProvider::DEFAULT_PROPERTIES[$name];

        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => [$name => [...$default, 'index' => 'exact']]]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([...$default, 'index' => ['exact']], $this->getSchemaData($type)['properties'][$name]);
    }

    #[DataProvider('defaultProperties')]
    public function testStrictSchemasKnowTheDefaultProperties(string $name): void
    {
        $type = $this->newLabel('Default');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'strict', 'properties' => ['title' => ['type' => 'string']]])->getStatusCode());

        $response = $this->runPostRequest('/', $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => ['title' => 'T']]);

        $this->assertIsCreatedResponse($response);
        $element = $this->getBody($this->runGetRequest('/'.$this->getUuidFromLocation($response), $this->getAdminWithoutCapabilityToken()))['data'];
        $this->assertArrayHasKey($name, $element, 'the API sets the default property, a strict schema must not reject it');
    }

    public function testBuiltInPropertiesOfBuiltInTypesCanNotBeRedefined(): void
    {
        $checked = 0;
        foreach (self::BUILT_IN_TYPES as $type) {
            $data = $this->getSchemaData($type);
            foreach ($data['properties'] as $name => $property) {
                $response = $this->putSchema($type, ['mode' => $data['mode'], 'properties' => [$name => $this->redefine($property)]]);

                $this->assertSame(400, $response->getStatusCode(), sprintf('%s.%s', $type, $name));
                $this->assertIsProblemResponse($response, 400);
                $this->assertStringContainsString(sprintf("The property '%s' of the built-in schema '%s'", $name, $type), (string) $this->getBody($response)['detail']);
                ++$checked;
            }
        }
        $this->assertGreaterThan(10, $checked);
    }

    #[Group('serial')]
    public function testAnIndexCanBeAddedToBuiltInPropertiesOfBuiltInTypes(): void
    {
        $checked = 0;
        foreach (self::BUILT_IN_TYPES as $type) {
            $data = $this->getSchemaData($type);
            foreach ($data['properties'] as $name => $property) {
                if (!in_array($property['type'], self::INDEXABLE_TYPES, true) || array_key_exists('index', $property)) {
                    continue;
                }
                $response = $this->putSchema($type, ['mode' => $data['mode'], 'properties' => [$name => [...$property, 'index' => 'exact']]]);

                $this->assertContains($response->getStatusCode(), [201, 204], sprintf('%s.%s', $type, $name));
                $this->assertSame(['exact'], $this->getSchemaData($type)['properties'][$name]['index']);
                ++$checked;
            }
            // leave the built-in schema as it was
            $this->runDeleteRequest('/schema/'.$type, $this->getSchemaAdminToken());
        }
        $this->assertGreaterThan(0, $checked);
    }
}
