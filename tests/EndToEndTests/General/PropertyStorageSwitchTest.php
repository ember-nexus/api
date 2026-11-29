<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Elastic\Elasticsearch\Client as ElasticsearchClient;
use Elastic\Elasticsearch\ClientBuilder as ElasticsearchClientBuilder;
use MongoDB\Client as MongoClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Short scalar values are stored in Neo4j, long strings (more than 1024 bytes), arrays and objects in MongoDB. When an
 * update changes which of the two a property belongs in, the value in the store it left must not survive: a stale short
 * value in Neo4j would shadow the new long value when reading, a stale long value would stay in MongoDB.
 *
 * Every test registers its own user and creates its own elements, so the tests do not depend on the reference dataset
 * state and can be run repeatedly.
 */
class PropertyStorageSwitchTest extends BaseRequestTestCase
{
    private const string SHORT = 'a short value';
    private const string OTHER_SHORT = 'another short value';

    private string $userId;
    private string $token;

    protected function setUp(): void
    {
        $email = sprintf('%s@property-storage-switch.general.localhost.dev', bin2hex(random_bytes(8)));
        $response = $this->runPostRequest('/register', null, ['type' => 'User', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertIsCreatedResponse($response);
        $this->userId = $this->getUuidFromLocation($response);

        $response = $this->runPostRequest('/token', null, ['type' => 'Token', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertSame(201, $response->getStatusCode());
        $this->token = $this->getBody($response)['token'];
    }

    private function longValue(string $character = 'L'): string
    {
        return str_repeat($character, 2000);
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

    private function update(string $method, string $id, array $data): ResponseInterface
    {
        $uri = sprintf('/%s', $id);
        $response = 'PUT' === $method
            ? $this->runPutRequest($uri, $this->token, $data)
            : $this->runPatchRequest($uri, $this->token, $data);
        $this->assertNoContentResponse($response);

        return $response;
    }

    private function readProperties(string $id): array
    {
        $response = $this->runGetRequest(sprintf('/%s', $id), $this->token);
        $this->assertSame(200, $response->getStatusCode());

        return $this->getBody($response)['data'];
    }

    private function getMongoDocument(string $collection, string $id): array
    {
        $document = (new MongoClient($_ENV['MONGO_AUTH']))->selectDatabase('ember-nexus')->selectCollection($collection)->findOne(['_id' => $id]);
        $this->assertNotNull($document);

        return $document->getArrayCopy();
    }

    private function getElasticsearchDocument(string $index, string $id): array
    {
        /** @var ElasticsearchClient $client */
        $client = ElasticsearchClientBuilder::create()->setHosts([$_ENV['ELASTIC_AUTH']])->build();

        return $client->get(['index' => $index, 'id' => $id])->asArray()['_source'];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function updateMethods(): array
    {
        return ['PATCH' => ['PATCH'], 'PUT' => ['PUT']];
    }

    #[DataProvider('updateMethods')]
    public function testShortStringBecomingLongIsReadBack(string $method): void
    {
        $id = $this->createNode(['text' => self::SHORT]);
        $this->assertSame(self::SHORT, $this->readProperties($id)['text']);

        $this->update($method, $id, ['text' => $this->longValue()]);

        $this->assertSame($this->longValue(), $this->readProperties($id)['text']);
        $this->assertSame($this->longValue(), $this->getMongoDocument('Data', $id)['text']);
        $this->assertSame($this->longValue(), $this->getElasticsearchDocument('node_data', $id)['text']);
    }

    #[DataProvider('updateMethods')]
    public function testLongStringBecomingShortIsReadBackAndTheLongValueIsGoneFromMongo(string $method): void
    {
        $id = $this->createNode(['text' => $this->longValue()]);
        $this->assertSame($this->longValue(), $this->readProperties($id)['text']);

        $this->update($method, $id, ['text' => self::SHORT]);

        $this->assertSame(self::SHORT, $this->readProperties($id)['text']);
        $this->assertArrayNotHasKey('text', $this->getMongoDocument('Data', $id));
        $this->assertSame(self::SHORT, $this->getElasticsearchDocument('node_data', $id)['text']);
    }

    public function testValueSwitchingBackAndForthAlwaysReadsTheLatestValue(): void
    {
        $id = $this->createNode(['text' => self::SHORT]);

        foreach ([$this->longValue('A'), self::OTHER_SHORT, $this->longValue('B'), $this->longValue('C'), self::SHORT] as $value) {
            $this->update('PATCH', $id, ['text' => $value]);
            $this->assertSame($value, $this->readProperties($id)['text']);
        }
        $this->assertArrayNotHasKey('text', $this->getMongoDocument('Data', $id));
    }

    public function testLongStringBecomingNumberLeavesNoLongValueBehind(): void
    {
        $id = $this->createNode(['value' => $this->longValue()]);

        $this->update('PATCH', $id, ['value' => 42]);

        $this->assertSame(42, $this->readProperties($id)['value']);
        $this->assertArrayNotHasKey('value', $this->getMongoDocument('Data', $id));
    }

    public function testNumberBecomingLongStringIsReadBack(): void
    {
        $id = $this->createNode(['value' => 42]);

        $this->update('PATCH', $id, ['value' => $this->longValue()]);

        $this->assertSame($this->longValue(), $this->readProperties($id)['value']);
    }

    public function testArrayBecomingShortStringIsReadBackAndTheArrayIsGoneFromMongo(): void
    {
        $id = $this->createNode(['value' => ['a', 'b']]);
        $this->assertSame(['a', 'b'], $this->readProperties($id)['value']);

        $this->update('PATCH', $id, ['value' => self::SHORT]);

        $this->assertSame(self::SHORT, $this->readProperties($id)['value']);
        $this->assertArrayNotHasKey('value', $this->getMongoDocument('Data', $id));
    }

    public function testShortStringBecomingArrayIsReadBack(): void
    {
        $id = $this->createNode(['value' => self::SHORT]);

        $this->update('PATCH', $id, ['value' => ['a', 'b']]);

        $this->assertSame(['a', 'b'], $this->readProperties($id)['value']);
    }

    public function testOtherPropertiesAreNotTouchedBySwitchingOne(): void
    {
        $id = $this->createNode(['text' => self::SHORT, 'other' => self::OTHER_SHORT, 'big' => $this->longValue('B'), 'list' => ['x']]);

        $this->update('PATCH', $id, ['text' => $this->longValue()]);

        $data = $this->readProperties($id);
        $this->assertSame($this->longValue(), $data['text']);
        $this->assertSame(self::OTHER_SHORT, $data['other']);
        $this->assertSame($this->longValue('B'), $data['big']);
        $this->assertSame(['x'], $data['list']);
    }

    public function testNothingIsAddedToMongoForPropertiesWhichStayShort(): void
    {
        $id = $this->createNode(['text' => self::SHORT]);

        $this->update('PATCH', $id, ['text' => self::OTHER_SHORT, 'count' => 3]);

        $this->assertArrayNotHasKey('text', $this->getMongoDocument('Data', $id));
        $this->assertArrayNotHasKey('count', $this->getMongoDocument('Data', $id));
    }

    public function testRemovingAPropertyViaPutRemovesItEverywhere(): void
    {
        $long = $this->createNode(['text' => $this->longValue()]);
        $short = $this->createNode(['text' => self::SHORT]);

        $this->update('PUT', $long, ['other' => self::SHORT]);
        $this->update('PUT', $short, ['other' => self::SHORT]);

        $this->assertArrayNotHasKey('text', $this->readProperties($long));
        $this->assertArrayNotHasKey('text', $this->readProperties($short));
    }

    #[DataProvider('updateMethods')]
    public function testRelationShortStringBecomingLongIsReadBack(string $method): void
    {
        $id = $this->createRelation(['text' => self::SHORT]);

        $this->update($method, $id, ['text' => $this->longValue()]);

        $this->assertSame($this->longValue(), $this->readProperties($id)['text']);
    }

    #[DataProvider('updateMethods')]
    public function testRelationLongStringBecomingShortIsReadBackAndTheLongValueIsGoneFromMongo(string $method): void
    {
        $id = $this->createRelation(['text' => $this->longValue()]);

        $this->update($method, $id, ['text' => self::SHORT]);

        $this->assertSame(self::SHORT, $this->readProperties($id)['text']);
        $this->assertArrayNotHasKey('text', $this->getMongoDocument('RELATED', $id));
    }
}
