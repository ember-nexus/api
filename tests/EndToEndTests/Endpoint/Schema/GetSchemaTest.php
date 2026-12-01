<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class GetSchemaTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testEveryoneCanReadTheCollection(): void
    {
        $user = $this->registerSchemaTestUser();

        foreach ([null, $user['token'], $this->getSchemaAdminToken()] as $token) {
            $response = $this->runGetRequest('/schema', $token);

            $this->assertIsCollectionResponse($response);
            $body = $this->getBody($response);
            $this->assertGreaterThan(0, $body['totalNodes']);
            $this->assertSame([], $body['relations']);
            foreach ($body['nodes'] as $node) {
                $this->assertSame('Schema', $node['type']);
            }
        }
    }

    public function testCollectionIsSortedByNameAndPaginated(): void
    {
        $first = $this->runGetRequest('/schema?pageSize=5', null);
        $second = $this->runGetRequest('/schema?pageSize=5&page=2', null);

        $this->assertIsCollectionResponse($first, 5);
        $this->assertIsCollectionResponse($second);
        $names = array_map(static fn (array $node): string => $node['data']['name'], [...$this->getBody($first)['nodes'], ...$this->getBody($second)['nodes']]);
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
        $this->assertNotNull($this->getBody($first)['links']['next']);
    }

    public function testSchemaOfABuiltInTypeIsReadable(): void
    {
        $response = $this->runGetRequest('/schema/SavedSearch', null);

        $this->assertIsNodeResponse($response, 'Schema');
        $data = $this->getBody($response)['data'];
        $this->assertSame('SavedSearch', $data['name']);
        $this->assertSame('node', $data['kind']);
        $this->assertSame('partial', $data['mode']);
        $this->assertTrue($data['builtIn']);
        $this->assertSame('object', $data['properties']['query']['type']);
    }

    public function testSchemaOfTheUserTypeNamesTheUniqueIdentifier(): void
    {
        $data = $this->getSchemaData('User', null);

        $this->assertSame(['type' => 'string', 'required' => false, 'index' => ['exact']], $data['properties']['email']);
    }

    public function testExistingTypesHaveASchema(): void
    {
        $data = $this->getSchemaData('Data', null);

        $this->assertSame('node', $data['kind']);
        $this->assertSame('auto', $data['mode']);
        $this->assertFalse($data['builtIn']);
        $this->assertGreaterThanOrEqual(1, $data['version']);
    }

    public function testExistingRelationTypesHaveASchema(): void
    {
        $data = $this->getSchemaData('OWNS', null);

        $this->assertSame('relation', $data['kind']);
    }

    public function testSchemaNodeHasTheMetadataOfEveryNode(): void
    {
        $data = $this->getSchemaData('Data', null);

        $this->assertArrayHasKey('createdAt', $data);
        $this->assertArrayHasKey('updatedAt', $data);
    }

    public function testUnknownTypeIsNotFound(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest('/schema/'.$this->newLabel('Unknown'), null), 404);
        $this->assertIsProblemResponse($this->runGetRequest('/schema/'.$this->newRelationType('UNKNOWN'), null), 404);
    }

    public function testInvalidTypeNameIsNotFound(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest('/schema/not-a-type', null), 404);
    }

    public function testInvalidTokenIsUnauthorized(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest('/schema', 'secret-token:doesNotExist'), 401);
    }

    public function testRevisionsOfAnUnknownTypeAreNotFound(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/schema/%s/revisions', $this->newLabel('Unknown')), null), 404);
    }
}
