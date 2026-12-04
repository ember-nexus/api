<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Hidden properties are stored but not part of element responses, vectors are hidden by default, and `internal` is
 * reserved for the built-in schemas.
 */
class PropertyVisibilityTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testHiddenPropertiesAreNotReturnedButStored(): void
    {
        $token = $this->getSchemaAdminToken();
        $type = $this->newLabel('Hid');
        $response = $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string'],
            'notes' => ['type' => 'string', 'visibility' => 'hidden'],
            'embedding' => ['type' => 'vector', 'dimensions' => 3],
            'shown' => ['type' => 'vector', 'dimensions' => 3, 'visibility' => 'public'],
        ]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $properties = $this->getSchemaData($type)['properties'];
        $this->assertArrayNotHasKey('visibility', $properties['title']);
        $this->assertSame('hidden', $properties['notes']['visibility']);
        $this->assertSame('hidden', $properties['embedding']['visibility']);
        $this->assertSame('public', $properties['shown']['visibility']);

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => ['title' => 'a', 'notes' => 'b', 'embedding' => [1, 2, 3], 'shown' => [1, 2, 3]]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $id = $this->getUuidFromLocation($response);

        $data = $this->getBody($this->runGetRequest('/'.$id, $token))['data'];
        $this->assertSame('a', $data['title']);
        $this->assertSame([1, 2, 3], $data['shown']);
        $this->assertArrayNotHasKey('notes', $data);
        $this->assertArrayNotHasKey('embedding', $data);
    }

    public function testInternalVisibilityIsRejectedForUsers(): void
    {
        $response = $this->putSchema($this->newLabel('Int'), ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'visibility' => 'internal']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('reserved for the built-in schemas', $this->getBody($response)['detail']);
    }

    public function testNestedVisibilityIsRejected(): void
    {
        $response = $this->putSchema($this->newLabel('Nest'), ['mode' => 'partial', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'visibility' => 'hidden']]]]]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testProductNamesAreRejectedAsStorage(): void
    {
        $response = $this->putSchema($this->newLabel('Old'), ['mode' => 'partial', 'properties' => ['a' => ['type' => 'string', 'storage' => 'neo4j']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("use 'graph' instead of 'neo4j'", $this->getBody($response)['detail']);
    }
}
