<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Elastic\Elasticsearch\ClientBuilder as ElasticsearchClientBuilder;
use Elastic\Elasticsearch\Exception\ClientResponseException;

/**
 * Properties which start with an underscore are internal, they are never part of the search documents. The two
 * properties which the search filters by are the only exceptions.
 */
class InternalPropertiesNotIndexedTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const int INDEXING_TIMEOUT_IN_SECONDS = 15;

    /**
     * @return array<string, mixed>
     */
    private function getIndexedDocument(string $index, string $id): array
    {
        $client = ElasticsearchClientBuilder::create()->setHosts([$_ENV['ELASTIC_AUTH']])->build();
        $deadline = time() + self::INDEXING_TIMEOUT_IN_SECONDS;
        do {
            try {
                /** @var array{_source: array<string, mixed>} $document */
                $document = $client->get(['index' => $index, 'id' => $id])->asArray();

                return $document['_source'];
            } catch (ClientResponseException $exception) {
                if (404 !== $exception->getCode()) {
                    throw $exception;
                }
            }
            usleep(250_000);
        } while (time() < $deadline);
        $this->fail(sprintf("Document '%s' in index '%s' was not indexed within %d seconds.", $id, $index, self::INDEXING_TIMEOUT_IN_SECONDS));
    }

    public function testInternalPropertiesOfMigrationsAreNotIndexed(): void
    {
        $type = $this->newLabel('Int');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'index' => 'exact']]]);
        $response = $this->runPostRequest('/migration', $this->getSchemaAdminToken(), ['schemaName' => $type]);
        $this->assertSame(201, $response->getStatusCode());
        $id = $this->getUuidFromLocation($response);

        $document = $this->getIndexedDocument('node_migration', $id);

        // positive control: the properties which are meant to be searched are indexed
        $this->assertSame('pending', $document['status']);
        $this->assertSame($type, $document['schemaName']);
        $this->assertArrayNotHasKey('_steps', $document);
    }

    public function testSearchAccessPropertiesAreStillIndexed(): void
    {
        $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $this->newLabel('Int'), 'data' => ['name' => 'a']]);
        $this->assertSame(201, $response->getStatusCode());
        $id = $this->getUuidFromLocation($response);

        $document = $this->getIndexedDocument('node_'.strtolower($this->getBody($this->runGetRequest('/'.$id, $this->getSchemaAdminToken()))['type']), $id);

        $this->assertArrayHasKey('_usersWithSearchAccess', $document);
        $this->assertSame('a', $document['name']);
        $this->assertSame([], array_values(array_filter(array_keys($document), static fn (string $key): bool => str_starts_with($key, '_') && !in_array($key, ['_usersWithSearchAccess', '_groupsWithSearchAccess'], true))));
    }
}
