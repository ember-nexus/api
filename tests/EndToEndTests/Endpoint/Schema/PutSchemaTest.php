<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PutSchemaTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testNewSchemaIsCreated(): void
    {
        $type = $this->newLabel('Book');

        $response = $this->putSchema($type, $this->bookDefinition());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertIsNodeResponse($this->runGetRequest('/schema/'.$type, null), 'Schema');
        $data = $this->getBody($response)['data'];
        $this->assertSame($type, $data['name']);
        $this->assertSame('node', $data['kind']);
        $this->assertSame('partial', $data['mode']);
        $this->assertSame(1, $data['version']);
        $this->assertFalse($data['builtIn']);
        $this->assertSame(['type' => 'string', 'required' => true, 'nullable' => false], $data['properties']['title']);
        $this->assertSame(['type' => 'integer', 'required' => false, 'nullable' => false], $data['properties']['year']);
        $this->assertSame(['type' => 'keyword', 'nullable' => false], $data['properties']['tags']['items']);
        $this->assertSame(['maxSize' => 1024, 'mimeTypes' => ['image/*']], $data['files']);
        $this->assertSame($this->getBody($response), $this->getBody($this->runGetRequest('/schema/'.$type, null)));
    }

    public function testNewRelationSchemaIsCreated(): void
    {
        $type = $this->newRelationType();

        $response = $this->putSchema($type, ['mode' => 'auto']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('relation', $this->getBody($response)['data']['kind']);
    }

    public function testSchemaIsCreatedAndReplacedWithTheSameRequest(): void
    {
        $type = $this->newLabel();
        $this->assertSame(201, $this->putSchema($type, $this->bookDefinition())->getStatusCode());

        $response = $this->putSchema($type, ['mode' => 'strict', 'properties' => ['name' => ['type' => 'string']]]);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->getBody($response)['data'];
        $this->assertSame(2, $data['version']);
        $this->assertSame('strict', $data['mode']);
        $this->assertSame(['name'], array_keys($data['properties']));
        $this->assertArrayNotHasKey('files', $data);
    }

    public function testSavingTheSameDefinitionAgainDoesNotChangeAnything(): void
    {
        $type = $this->newLabel();
        $first = $this->getBody($this->putSchema($type, $this->bookDefinition()));

        $response = $this->putSchema($type, $this->bookDefinition());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($first, $this->getBody($response));
        $this->assertCount(1, $this->getRevisions($type));
    }

    public function testSchemaOfAnExistingTypeIsReplaced(): void
    {
        $response = $this->putSchema('Data', ['mode' => 'auto']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Data', $this->getBody($response)['data']['name']);
    }

    public function testBuiltInSchemasCanBeExtended(): void
    {
        $definition = $this->getSchemaData('SavedSearch');
        $extended = [
            'mode' => 'partial',
            'properties' => [...$definition['properties'], 'description' => ['type' => 'text']],
        ];

        $response = $this->putSchema('SavedSearch', $extended);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->getBody($response)['data'];
        $this->assertTrue($data['builtIn']);
        $this->assertArrayHasKey('query', $data['properties']);
        $this->assertArrayHasKey('description', $data['properties']);
        $this->assertSame(204, $this->runDeleteRequest('/schema/SavedSearch', $this->getSchemaAdminToken())->getStatusCode());
    }

    public function testBuiltInPropertiesAreAddedAgain(): void
    {
        $response = $this->putSchema('SavedSearch', ['mode' => 'partial', 'properties' => ['tag' => ['type' => 'keyword']]]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['tag', 'query'], array_keys($this->getBody($response)['data']['properties']));
        $this->runDeleteRequest('/schema/SavedSearch', $this->getSchemaAdminToken());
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
        $first = $this->getBody($this->putSchema($type, ['mode' => 'auto']))['id'];
        $second = $this->getBody($this->putSchema($type, ['mode' => 'auto']))['id'];

        $this->assertSame($first, $second);
        $this->assertSame($first, $this->getBody($this->runGetRequest('/schema/'.$type, null))['id']);
    }
}
