<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class PutSchemaTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testNewSchemaIsCreated(): void
    {
        $type = $this->newLabel('Book');

        $response = $this->putSchema($type, $this->bookDefinition());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody(), 'like the writes of elements, without body');
        $this->assertSame('/schema/'.$type, $response->getHeaderLine('Location'));
        $this->assertIsNodeResponse($this->runGetRequest('/schema/'.$type, null), 'Schema');
        $data = $this->getSchemaData($type);
        $this->assertSame($type, $data['name']);
        $this->assertSame('node', $data['kind']);
        $this->assertSame('partial', $data['mode']);
        $this->assertSame(1, $data['version']);
        $this->assertFalse($data['builtIn']);
        $this->assertSame(['type' => 'string', 'required' => true], $data['properties']['title']);
        $this->assertSame(['type' => 'integer', 'required' => false], $data['properties']['year']);
        $this->assertSame(['type' => 'string', 'nullable' => false], $data['properties']['tags']['items']);
        $this->assertSame(['maxSize' => 1024, 'mimeTypes' => ['image/*']], $data['files']);
    }

    public function testNullableIsOnlyKnownForListItems(): void
    {
        $this->assertIsProblemResponse($this->putSchema($this->newLabel('Book'), ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'nullable' => true]]]), 400);
        $this->assertSame(201, $this->putSchema($this->newLabel('Book'), ['mode' => 'partial', 'properties' => ['tags' => ['type' => 'list', 'items' => ['type' => 'string', 'nullable' => true]]]])->getStatusCode());
    }

    public function testNewRelationSchemaIsCreated(): void
    {
        $type = $this->newRelationType();

        $response = $this->putSchema($type, ['mode' => 'auto']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('relation', $this->getSchemaData($type)['kind']);
    }

    public function testSchemaIsCreatedAndReplacedWithTheSameRequest(): void
    {
        $type = $this->newLabel();
        $this->assertSame(201, $this->putSchema($type, $this->bookDefinition())->getStatusCode());

        $response = $this->putSchema($type, ['mode' => 'strict', 'properties' => ['name' => ['type' => 'string']]]);

        $this->assertSame(204, $response->getStatusCode());
        $data = $this->getSchemaData($type);
        $this->assertSame(2, $data['version']);
        $this->assertSame('strict', $data['mode']);
        $this->assertSame(['name'], array_keys($data['properties']));
        $this->assertNull($data['files'], 'every key of the definition is part of the response');
    }

    public function testSavingTheSameDefinitionAgainDoesNotChangeAnything(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $first = $this->getSchemaData($type);

        $response = $this->putSchema($type, $this->bookDefinition());

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame($first, $this->getSchemaData($type));
        $this->assertCount(1, $this->getRevisions($type));
    }

    public function testSchemaOfAnExistingTypeIsReplaced(): void
    {
        $response = $this->putSchema('Data', ['mode' => 'auto']);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('Data', $this->getSchemaData('Data')['name']);
    }

    #[Group('serial')]
    public function testBuiltInSchemasCanBeExtended(): void
    {
        $definition = $this->getSchemaData('SavedSearch');
        $extended = [
            'mode' => 'partial',
            'properties' => [...$definition['properties'], 'description' => ['type' => 'string']],
        ];

        $response = $this->putSchema('SavedSearch', $extended);

        $this->assertSame(204, $response->getStatusCode());
        $data = $this->getSchemaData('SavedSearch');
        $this->assertTrue($data['builtIn']);
        $this->assertArrayHasKey('query', $data['properties']);
        $this->assertArrayHasKey('description', $data['properties']);
        $this->assertSame(204, $this->runDeleteRequest('/schema/SavedSearch', $this->getSchemaAdminToken())->getStatusCode());
    }

    #[Group('serial')]
    public function testBuiltInPropertiesAreAddedAgain(): void
    {
        $response = $this->putSchema('SavedSearch', ['mode' => 'partial', 'properties' => ['tag' => ['type' => 'string']]]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(['tag', 'query'], array_keys($this->getSchemaData('SavedSearch')['properties']));
        $this->runDeleteRequest('/schema/SavedSearch', $this->getSchemaAdminToken());
    }

    #[Group('serial')]
    public function testSettingsOfBuiltInPropertiesWhichAreLeftOutAreAddedAutomatically(): void
    {
        $identifier = array_key_first($this->getSchemaData('User')['properties']);

        $response = $this->putSchema('User', ['mode' => 'partial', 'properties' => [$identifier => ['type' => 'string']]]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(['exact'], $this->getSchemaData('User')['properties'][$identifier]['index']);
        $this->runDeleteRequest('/schema/User', $this->getSchemaAdminToken());
    }

    public function testContradictingBuiltInPropertiesNameTheBuiltInDefinition(): void
    {
        $identifier = array_key_first($this->getSchemaData('User')['properties']);

        $response = $this->putSchema('User', ['mode' => 'partial', 'properties' => [$identifier => ['type' => 'integer']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('"index":"exact"', $this->getBody($response)['detail']);
    }

    public function testIndexSettingIsStored(): void
    {
        $type = $this->newLabel('Idx');
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'a' => ['type' => 'string', 'index' => 'exact'],
            'b' => ['type' => 'string', 'index' => ['default' => 'fulltext', 'neo4j' => false]],
            'c' => ['type' => 'vector', 'dimensions' => 3, 'index' => 'vector'],
        ]]);

        $this->assertSame(201, $response->getStatusCode());
        $properties = $this->getSchemaData($type)['properties'];
        // responses always state intents as lists
        $this->assertSame(['exact'], $properties['a']['index']);
        $this->assertSame(['default' => ['fulltext'], 'neo4j' => false], $properties['b']['index']);
        $this->assertSame(['vector'], $properties['c']['index']);
    }

    public function testBuiltInPropertiesCanNotBeOverruled(): void
    {
        $response = $this->putSchema('SavedSearch', ['mode' => 'partial', 'properties' => ['query' => ['type' => 'string']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("'query' of the built-in schema 'SavedSearch'", $this->getBody($response)['detail']);
    }

    public function testBuiltInSchemasCanNotBeWeakened(): void
    {
        $this->assertIsProblemResponse($this->putSchema('User', ['mode' => 'auto']), 400);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'without mode' => [['properties' => []]];
        yield 'unknown mode' => [['mode' => 'loose']];
        yield 'unknown property' => [['mode' => 'auto', 'severity' => []]];
        yield 'auto with properties' => [['mode' => 'auto', 'properties' => ['a' => ['type' => 'string']]]];
        yield 'unknown property type' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'uuid']]]];
        yield 'internal property name' => [['mode' => 'partial', 'properties' => ['_a' => ['type' => 'string']]]];
        yield 'unknown index intent' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'index' => 'fast']]]];
        yield 'intent for other type' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'integer', 'index' => 'fulltext']]]];
        yield 'index of unknown database' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'index' => ['memgraph' => 'exact']]]]];
        yield 'database without the intent' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'index' => ['mongodb' => 'vector']]]]];
        yield 'nested index in neo4j' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'index' => ['neo4j' => 'exact']]]]]]];
        yield 'line type' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'line']]]];
        yield 'geo dimensions' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'point', 'dimensions' => 4]]]];
        yield 'geo index' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'point', 'index' => 'exact']]]];
        yield 'removed indexed setting' => [['mode' => 'partial', 'properties' => ['a' => ['type' => 'vector', 'dimensions' => 3, 'indexed' => true]]]];
        yield 'invalid file size' => [['mode' => 'auto', 'files' => ['maxSize' => -1]]];
        yield 'invalid mime type' => [['mode' => 'auto', 'files' => ['mimeTypes' => ['png']]]];
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsAreRejectedAndNothingIsWritten(array $definition): void
    {
        $type = $this->newLabel();

        $this->assertIsProblemResponse($this->putSchema($type, $definition), 400);
        $this->assertIsProblemResponse($this->runGetRequest('/schema/'.$type, null), 404);
    }

    public function testNewTypesHaveToFollowTheNamingRules(): void
    {
        foreach (['lowercase', 'Mixed_Snake', 'HAS_', 'With1-Dash'] as $name) {
            $response = $this->putSchema($name, ['mode' => 'auto']);

            $this->assertContains($response->getStatusCode(), [400, 404], $name);
        }
        $response = $this->putSchema('lowercase', ['mode' => 'auto']);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('UpperCamelCase', $this->getBody($response)['detail']);
    }

    public function testBodyHasToBeAJsonObject(): void
    {
        $response = $this->runPutRequest('/schema/'.$this->newLabel(), $this->getSchemaAdminToken(), [['mode' => 'auto']]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testTokenWithoutCapabilityIsForbidden(): void
    {
        $this->assertIsProblemResponse($this->putSchema($this->newLabel(), ['mode' => 'auto'], $this->getAdminWithoutCapabilityToken()), 403);
    }

    public function testRegisteredUserIsForbidden(): void
    {
        $this->assertIsProblemResponse($this->putSchema($this->newLabel(), ['mode' => 'auto'], $this->registerSchemaTestUser()['token']), 403);
    }

    public function testAnonymousUserIsForbidden(): void
    {
        $response = $this->runPutRequest('/schema/'.$this->newLabel(), null, ['mode' => 'auto']);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testInvalidTokenIsUnauthorized(): void
    {
        $this->assertIsProblemResponse($this->putSchema($this->newLabel(), ['mode' => 'auto'], 'secret-token:doesNotExist'), 401);
    }

    public function testRepeatedCreationOfTheSameSchemaKeepsTheSameNode(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);
        $first = $this->getBody($this->runGetRequest('/schema/'.$type, null))['id'];
        $this->putSchema($type, ['mode' => 'strict']);

        $this->assertSame($first, $this->getBody($this->runGetRequest('/schema/'.$type, null))['id']);
    }

    public function testTheResponseOfGetCanBeWrittenBack(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $data = $this->getSchemaData($type);
        $data['mode'] = 'strict';

        $this->assertSame(204, $this->putSchema($type, $data)->getStatusCode(), 'the read-only fields match the stored schema');
        $this->assertSame('strict', $this->getSchemaData($type)['mode']);

        $this->assertSame(204, $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['mode' => 'partial', 'version' => 2])->getStatusCode());
    }

    public function testReadOnlyFieldsHaveToMatch(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $data = $this->getSchemaData($type);

        $response = $this->putSchema($type, [...$data, 'name' => 'Other']);
        $this->assertIsProblemResponse($response, 400);
        $this->assertStringStartsWith('name:', (string) $this->getBody($response)['detail']);
        $this->assertIsProblemResponse($this->putSchema($type, [...$data, 'kind' => 'relation']), 400);
        $this->assertIsProblemResponse($this->putSchema($type, [...$data, 'builtIn' => true]), 400);

        $response = $this->putSchema($type, [...$data, 'version' => 7]);
        $this->assertIsProblemResponse($response, 409);
        $this->assertStringStartsWith('version:', (string) $this->getBody($response)['detail']);
        $this->assertSame(1, $this->getSchemaData($type)['version'], 'nothing was changed');
    }

    public function testEveryKeyOfTheDefinitionIsPartOfTheResponse(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);

        $data = $this->getSchemaData($type);

        $this->assertSame(['name', 'kind', 'builtIn', 'version', 'mode', 'properties', 'files', 'rules', 'placement', 'indices', 'createdAt', 'createdBy', 'updatedAt', 'updatedBy'], array_keys($data));
        $this->assertSame([], $data['properties']);
        $this->assertNull($data['files']);
        $this->assertSame([], $data['rules']);
        $this->assertNull($data['placement']);
        $this->assertNull($data['indices']);
    }
}
