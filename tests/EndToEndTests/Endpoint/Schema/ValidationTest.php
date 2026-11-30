<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class ValidationTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $type, array $data, ?string $token = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->runPostRequest('/', $token ?? $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => $data]);
    }

    private function definedType(string $mode = 'partial'): string
    {
        $type = $this->newLabel('Val');
        $this->assertSame(201, $this->putSchema($type, [
            'mode' => $mode,
            'properties' => [
                'title' => ['type' => 'string', 'required' => true],
                'pages' => ['type' => 'integer'],
                'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']],
                'author' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'required' => true]]],
            ],
        ])->getStatusCode());

        return $type;
    }

    public function testValidElementsAreCreated(): void
    {
        $type = $this->definedType();

        $response = $this->create($type, ['title' => 'T', 'pages' => 3, 'tags' => ['a'], 'author' => ['name' => 'x'], 'free' => true]);

        $this->assertIsCreatedResponse($response);
    }

    public function testWrongTypesAreRejected(): void
    {
        $type = $this->definedType();

        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'pages' => 'three']), 400);
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'tags' => ['a', 1]]), 400);
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'author' => ['age' => 3]]), 400);
    }

    public function testRequiredPropertiesAreEnforced(): void
    {
        $type = $this->definedType();

        $this->assertIsProblemResponse($this->create($type, ['pages' => 1]), 400);
    }

    public function testUpdatesAreValidated(): void
    {
        $type = $this->definedType();
        $id = $this->getUuidFromLocation($this->create($type, ['title' => 'T']));
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['pages' => 4])->getStatusCode());
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['pages' => 'x']), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['title' => null]), 400);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$id, $token, ['pages' => 1]), 400);
        $this->assertSame(204, $this->runPutRequest('/'.$id, $token, ['title' => 'new'])->getStatusCode());
    }

    public function testStrictSchemasRejectUndefinedProperties(): void
    {
        $type = $this->definedType('strict');

        $this->assertIsCreatedResponse($this->create($type, ['title' => 'T']));
        $this->assertIsProblemResponse($this->create($type, ['title' => 'T', 'free' => 1]), 400);
    }

    public function testAutoSchemasAcceptEverything(): void
    {
        $type = $this->newLabel('Auto');
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertIsCreatedResponse($this->create($type, ['a' => 1, 'b' => ['c' => [1, 2]]]));
    }

    public function testResettingTheSchemaRemovesTheValidation(): void
    {
        $type = $this->definedType();
        $this->runDeleteRequest('/schema/'.$type, $this->getSchemaAdminToken());

        $this->assertIsCreatedResponse($this->create($type, ['pages' => 'x']));
    }

    public function testBuiltInSavedSearchQueryIsAnObject(): void
    {
        $response = $this->create('SavedSearch', ['query' => 'text']);

        $this->assertIsProblemResponse($response, 400);
    }
}
