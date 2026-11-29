<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Elastic\Elasticsearch\ClientBuilder as ElasticsearchClientBuilder;
use MongoDB\Client as MongoClient;

/**
 * Neo4j deletes a property which is set to null. MongoDB and Elasticsearch must not keep it as an explicit null either:
 * a removed property leaves no key behind in any store. The API hides such nulls when reading, so this checks the
 * stores directly.
 *
 * Every test registers its own user and creates its own elements, so the tests can be run repeatedly.
 */
class NullPropertyStorageTest extends BaseRequestTestCase
{
    private string $userId;
    private string $token;

    protected function setUp(): void
    {
        $email = sprintf('%s@null-property-storage.general.localhost.dev', bin2hex(random_bytes(8)));
        $response = $this->runPostRequest('/register', null, ['type' => 'User', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertIsCreatedResponse($response);
        $this->userId = $this->getUuidFromLocation($response);
        $response = $this->runPostRequest('/token', null, ['type' => 'Token', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertSame(201, $response->getStatusCode());
        $this->token = $this->getBody($response)['token'];
    }

    private function createNode(array $data): string
    {
        $response = $this->runPostRequest(sprintf('/%s', $this->userId), $this->token, ['type' => 'Data', 'data' => $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function createRelation(array $data): string
    {
        $start = $this->createNode(['name' => 'start']);
        $end = $this->createNode(['name' => 'end']);
        $response = $this->runPostRequest('/', $this->token, ['type' => 'RELATED', 'start' => $start, 'end' => $end, 'data' => $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function mongoDocument(string $collection, string $id): array
    {
        $document = (new MongoClient($_ENV['MONGO_AUTH']))->selectDatabase('ember-nexus')->selectCollection($collection)->findOne(['_id' => $id]);
        $this->assertNotNull($document);

        return $document->getArrayCopy();
    }

    private function elasticDocument(string $index, string $id): array
    {
        return ElasticsearchClientBuilder::create()->setHosts([$_ENV['ELASTIC_AUTH']])->build()
            ->get(['index' => $index, 'id' => $id])->asArray()['_source'];
    }

    private function assertNoNullValues(array $document): void
    {
        $this->assertSame([], array_keys(array_filter($document, static fn ($value) => null === $value)), 'document must not contain explicit nulls');
    }

    public function testPutWhichDropsPropertiesLeavesNoNullInAnyStore(): void
    {
        $id = $this->createNode(['short' => 'value', 'long' => str_repeat('L', 2000), 'list' => ['a']]);

        $response = $this->runPutRequest(sprintf('/%s', $id), $this->token, ['kept' => 'value']);
        $this->assertNoContentResponse($response);

        $mongo = $this->mongoDocument('Data', $id);
        $this->assertNoNullValues($mongo);
        foreach (['short', 'long', 'list'] as $name) {
            $this->assertArrayNotHasKey($name, $mongo);
            $this->assertArrayNotHasKey($name, $this->elasticDocument('node_data', $id));
        }
        $this->assertNoNullValues($this->elasticDocument('node_data', $id));
    }

    public function testPatchWithNullRemovesThePropertyFromEveryStore(): void
    {
        $id = $this->createNode(['short' => 'value', 'long' => str_repeat('L', 2000)]);

        $response = $this->runPatchRequest(sprintf('/%s', $id), $this->token, ['short' => null, 'long' => null]);
        $this->assertNoContentResponse($response);

        $this->assertNoNullValues($this->mongoDocument('Data', $id));
        $this->assertNoNullValues($this->elasticDocument('node_data', $id));
        $this->assertArrayNotHasKey('short', $this->getBody($this->runGetRequest(sprintf('/%s', $id), $this->token))['data']);
    }

    public function testMovingAPropertyBetweenStoresLeavesNoNullInMongo(): void
    {
        $id = $this->createNode(['text' => str_repeat('L', 2000)]);

        $this->assertNoContentResponse($this->runPatchRequest(sprintf('/%s', $id), $this->token, ['text' => 'short']));

        $this->assertNoNullValues($this->mongoDocument('Data', $id));
        $this->assertSame('short', $this->getBody($this->runGetRequest(sprintf('/%s', $id), $this->token))['data']['text']);
    }

    public function testRelationLeavesNoNullInAnyStore(): void
    {
        $id = $this->createRelation(['short' => 'value', 'long' => str_repeat('L', 2000)]);

        $this->assertNoContentResponse($this->runPutRequest(sprintf('/%s', $id), $this->token, ['kept' => 'value']));

        $this->assertNoNullValues($this->mongoDocument('RELATED', $id));
        $this->assertNoNullValues($this->elasticDocument('relation_related', $id));
    }
}
