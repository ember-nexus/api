<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use PHPUnit\Framework\Attributes\Group;

/**
 * Executes `cron:calculate-embeddings`, which calculates the vectors of embeddings with the embedding provider `test`
 * (the service text-embeddings-inference), for the type `KnowledgeArticle` of the scenario `endpoint.search.embedding` of the
 * reference dataset. Its vector `descriptionEmbedding` is calculated from the title and the description.
 *
 * Vectors are only compared for equality and checked for whether a kNN query finds their element, never for their
 * ranking.
 */
#[Group('command')]
class CronCalculateEmbeddingsTest extends BaseCronTestCase
{
    private const string SEARCHER_TOKEN = 'secret-token:l3yBThGQKYT04HtP2GczWF';
    private const string SEARCHER_ID = '02IiNr0GPRh8IoTyJhhpoI3h2bpn2GRg75sBh';
    private const string ADMIN_EMAIL = 'admin@roles.user.endpoint.localhost.dev';

    private function adminToken(): string
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::ADMIN_EMAIL,
            'password' => '1234',
            'capabilities' => ['schema.manage'],
        ]);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getBody($response)['token'];
    }

    private function createArticle(string $title, ?string $description): string
    {
        $data = ['title' => $title];
        if (null !== $description) {
            $data['description'] = $description;
        }
        $response = $this->runPostRequest('/', self::SEARCHER_TOKEN, ['type' => 'KnowledgeArticle', 'data' => $data]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return list<float>|null
     */
    private function getVector(string $id, string $type = 'KnowledgeArticle', string $property = 'descriptionEmbedding'): ?array
    {
        // Elasticsearch 9 leaves vectors out of the _source by default (index.mapping.exclude_source_vectors), unless they
        // are asked for explicitly
        $document = $this->getElasticsearchClient()->get(['index' => 'node_'.strtolower($type), 'id' => $id, '_source_includes' => $property])->asArray();

        return $document['_source'][$property] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(string $id): array
    {
        return $this->getBody($this->runGetRequest('/'.$id, self::SEARCHER_TOKEN))['data'];
    }

    private function calculateEmbeddings(): string
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:calculate-embeddings');
        $this->assertSame(0, $exitCode, $output);

        return $output;
    }

    /**
     * @return list<string> ids of the articles which a kNN query for the text finds
     */
    private function findByText(string $text): array
    {
        $response = $this->runPostRequest('/search', self::SEARCHER_TOKEN, ['steps' => [
            ['type' => 'text-embedding', 'query' => $text, 'parameters' => ['provider' => 'test']],
            [
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => ['knn' => ['field' => 'descriptionEmbedding', 'query_vector' => '{{ stepResults[0].vector }}', 'num_candidates' => 100]],
                'parameters' => ['nodeTypes' => ['KnowledgeArticle'], 'pageSize' => 100],
            ],
        ]]);
        $this->assertIsSearchResultResponse($response);

        return array_column($this->getBody($response)['results']['elements'], 'id');
    }

    /**
     * Elasticsearch only refreshes near-real-time, so a vector which was just written is searchable a moment later;
     * this polls briefly rather than asserting on the very first attempt.
     */
    private function assertIsFoundByText(string $id, string $text): void
    {
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            if (in_array($id, $this->findByText($text), true)) {
                break;
            }
            usleep(300_000);
        }
        $this->assertContains($id, $this->findByText($text));
    }

    public function testNewElementsGetTheirVectorFromTheBackgroundJob(): void
    {
        $id = $this->createArticle('Green tea', 'A drink made from steamed tea leaves, popular in Japan.');
        $this->assertNull($this->getVector($id), 'new elements have no vector until the background job ran');
        $before = $this->getData($id);
        // updatedAt has a resolution of seconds
        sleep(1);

        $output = $this->calculateEmbeddings();

        $this->assertStringContainsString('queued element(s)', $output);
        $vector = $this->getVector($id);
        $this->assertIsArray($vector);
        $this->assertCount(384, $vector);
        $after = $this->getData($id);
        $this->assertNotSame($before['updatedAt'], $after['updatedAt'], 'the new vector changes updatedAt');
        $this->assertSame(self::SEARCHER_ID, $after['updatedBy'], 'the background job does not change updatedBy');
        $this->assertArrayNotHasKey('descriptionEmbedding', $after);
        $this->assertIsFoundByText($id, 'Green tea: A drink made from steamed tea leaves, popular in Japan.');
    }

    public function testUnchangedTextsAreNotCalculatedAgain(): void
    {
        $id = $this->createArticle('Bonsai', 'A small tree, grown in a pot and shaped by pruning.');
        $this->calculateEmbeddings();
        $vector = $this->getVector($id);
        $this->assertIsArray($vector);

        $this->assertSame(204, $this->runPatchRequest('/'.$id, self::SEARCHER_TOKEN, ['note' => 'not part of the text'])->getStatusCode());
        $patched = $this->getData($id);
        sleep(1);
        $this->calculateEmbeddings();

        $this->assertSame($vector, $this->getVector($id));
        $this->assertSame($patched['updatedAt'], $this->getData($id)['updatedAt'], 'nothing was written');
    }

    public function testChangedTextsAreCalculatedAgainAndTheOldVectorStaysMeanwhile(): void
    {
        $id = $this->createArticle('Kayak', 'A narrow boat, moved with a double-bladed paddle.');
        $this->calculateEmbeddings();
        $oldVector = $this->getVector($id);
        $this->assertIsArray($oldVector);

        $this->assertSame(204, $this->runPatchRequest('/'.$id, self::SEARCHER_TOKEN, ['title' => 'Canoe'])->getStatusCode());
        $this->assertSame($oldVector, $this->getVector($id), 'the old vector stays until the new one is calculated');
        $this->calculateEmbeddings();

        $newVector = $this->getVector($id);
        $this->assertIsArray($newVector);
        $this->assertNotSame($oldVector, $newVector);
        $this->assertIsFoundByText($id, 'Canoe: A narrow boat, moved with a double-bladed paddle.');
    }

    public function testRemovedTextsRemoveTheVectorRightAway(): void
    {
        $id = $this->createArticle('Lantern', 'A portable lamp with a protective frame around the flame.');
        $this->calculateEmbeddings();
        $this->assertIsArray($this->getVector($id));

        // the source returns nil without a description
        $this->assertSame(204, $this->runPatchRequest('/'.$id, self::SEARCHER_TOKEN, ['description' => null])->getStatusCode());

        $this->assertNull($this->getVector($id));
        $this->calculateEmbeddings();
        $this->assertNull($this->getVector($id));
    }

    public function testElementsWithoutTextGetNoVector(): void
    {
        $id = $this->createArticle('Untitled', null);
        $this->calculateEmbeddings();

        $this->assertNull($this->getVector($id));
    }

    public function testPutKeepsTheVector(): void
    {
        $id = $this->createArticle('Telescope', 'An optical instrument which makes distant objects appear closer.');
        $this->calculateEmbeddings();
        $vector = $this->getVector($id);
        $this->assertIsArray($vector);

        $response = $this->runPutRequest('/'.$id, self::SEARCHER_TOKEN, ['title' => 'Telescope', 'description' => 'An optical instrument which makes distant objects appear closer.']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame($vector, $this->getVector($id));
    }

    public function testFailingSourcesDoNotBlockWrites(): void
    {
        $adminToken = $this->adminToken();
        $type = 'Emb'.bin2hex(random_bytes(5));
        $response = $this->runPutRequest('/schema/'.$type, $adminToken, ['mode' => 'partial', 'properties' => [
            'title' => ['type' => 'string'],
            // returns an integer instead of a text
            'titleEmbedding' => ['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'len(document.title ?? "")'], 'index' => 'vector'],
        ]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $response = $this->runPostRequest('/', $adminToken, ['type' => $type, 'data' => ['title' => 'Hello']]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $id = $this->getUuidFromLocation($response);
        $this->calculateEmbeddings();

        $this->assertNull($this->getVector($id, $type, 'titleEmbedding'));
    }

    public function testEmbeddingsOfSchemasAreValidated(): void
    {
        $adminToken = $this->adminToken();
        $type = 'Emb'.bin2hex(random_bytes(5));
        $invalidDefinitions = [
            ['type' => 'vector', 'embedding' => ['provider' => 'unknown', 'source' => 'document.title']],
            ['type' => 'vector', 'dimensions' => 3, 'embedding' => ['provider' => 'test', 'source' => 'document.title']],
            ['type' => 'vector', 'embedding' => ['provider' => 'test', 'source' => 'document.title +']],
            ['type' => 'string', 'embedding' => ['provider' => 'test', 'source' => 'document.title']],
        ];
        foreach ($invalidDefinitions as $definition) {
            $response = $this->runPutRequest('/schema/'.$type, $adminToken, ['mode' => 'partial', 'properties' => ['v' => $definition]]);
            $this->assertIsProblemResponse($response, 400);
        }
    }
}
