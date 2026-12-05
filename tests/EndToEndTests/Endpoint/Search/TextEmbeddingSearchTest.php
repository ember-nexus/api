<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Search;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The search step `text-embedding` and kNN queries of Elasticsearch, with the scenario `endpoint.search.embedding` of the
 * reference dataset: articles with precomputed vectors of the embedding provider `test` (the service
 * text-embeddings-inference), one of them owned by another user.
 *
 * The vectors are only used to check whether an element is part of a result, not how it is ranked: the query of the
 * kNN tests is the text of an article itself, whose own vector is always the nearest one.
 */
class TextEmbeddingSearchTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:l3yBThGQKYT04HtP2GczWF';
    private const string TOKEN_WITHOUT_CAPABILITY = 'secret-token:tB69t4ZMAHYAuBka7LoUWy';
    private const string MONSTERA = '02IiNr0GPRh8qI11qqd5gmiDJDW1RDIJ6shU3';
    private const string SOURDOUGH = '02IiNr0GPRh8yeu4k5NbyGhla4mDL5NbcbpsV';
    private const string MOUNTAIN_BIKE = '02IiNr0GPRh971naZquHFfpuOO89XxD01he2z';
    private const string ESPRESSO = '02IiNr0GPRh9FOgqcIYpqkrpwVgmyBJi0Utt7';
    /** owned by another user, the searching user can not read it */
    private const string SAILING_YACHT = '02IiNr0GPRh9NlYqPMCXIUpcaGVGUAisCB0Qj';
    private const string ESPRESSO_TEXT = 'Espresso: Strong coffee, brewed by forcing hot water through finely ground coffee beans.';
    private const string SAILING_YACHT_TEXT = 'Sailing yacht: A boat with sails, used for leisure trips on lakes and the sea.';

    /**
     * @return array<string, mixed>
     */
    private static function embeddingStep(mixed $text, string $provider = 'test'): array
    {
        return ['type' => 'text-embedding', 'query' => $text, 'parameters' => ['provider' => $provider]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function knnStep(int $numCandidates): array
    {
        return [
            'type' => 'elasticsearch-query-dsl-mixin',
            'query' => ['knn' => ['field' => 'descriptionEmbedding', 'query_vector' => '{{ stepResults[0].vector }}', 'num_candidates' => $numCandidates]],
            'parameters' => ['nodeTypes' => ['KnowledgeArticle']],
        ];
    }

    /**
     * @param list<array<string, mixed>> $steps
     */
    private function search(array $steps, ?string $token = self::TOKEN): ResponseInterface
    {
        return $this->runPostRequest('/search', $token, ['steps' => $steps]);
    }

    /**
     * @return list<string>
     */
    private function getElementIds(ResponseInterface $response): array
    {
        $this->assertIsSearchResultResponse($response);

        return array_column($this->getBody($response)['results']['elements'], 'id');
    }

    public function testTheStepReturnsTheVectorOfTheText(): void
    {
        $response = $this->search([self::embeddingStep('a hot drink')]);

        $this->assertIsSearchResultResponse($response);
        $results = $this->getBody($response)['results'];
        $this->assertSame('test', $results['provider']);
        $this->assertSame(384, $results['dimensions']);
        $this->assertCount(384, $results['vector']);
        foreach ($results['vector'] as $value) {
            $this->assertIsNumeric($value);
        }
    }

    public function testTheCapabilityIsRequired(): void
    {
        $this->assertIsProblemResponse($this->search([self::embeddingStep('a hot drink')], self::TOKEN_WITHOUT_CAPABILITY), 403);
        $this->assertIsProblemResponse($this->search([self::embeddingStep('a hot drink')], null), 403);
    }

    public function testInvalidStepsAreRejected(): void
    {
        $this->assertIsProblemResponse($this->search([self::embeddingStep('a hot drink', 'unknown')]), 400);
        $this->assertIsProblemResponse($this->search([self::embeddingStep('')]), 400);
        $this->assertIsProblemResponse($this->search([self::embeddingStep(['text' => 'a'])]), 400);
    }

    public function testTheTextCanBeAnExpression(): void
    {
        $response = $this->runPostRequest('/search', self::TOKEN, [
            'steps' => [self::embeddingStep('{{ text }}'), self::knnStep(10)],
            'parameters' => ['text' => self::ESPRESSO_TEXT],
        ]);

        $this->assertContains(self::ESPRESSO, $this->getElementIds($response));
    }

    public function testKnnQueriesFindTheAccessibleArticles(): void
    {
        $ids = $this->getElementIds($this->search([self::embeddingStep(self::ESPRESSO_TEXT), self::knnStep(10)]));

        $this->assertEqualsCanonicalizing([self::MONSTERA, self::SOURDOUGH, self::MOUNTAIN_BIKE, self::ESPRESSO], $ids);
    }

    /**
     * Elasticsearch applies filters outside of a kNN query only to the nearest documents it found. The API adds the
     * access filter to the kNN query itself, so the nearest accessible documents are found: even with a single
     * candidate, and a query which matches the inaccessible article exactly, an accessible article is returned.
     */
    public function testInaccessibleArticlesDoNotHideAccessibleOnes(): void
    {
        $ids = $this->getElementIds($this->search([self::embeddingStep(self::SAILING_YACHT_TEXT), self::knnStep(1)]));

        $this->assertCount(1, $ids);
        $this->assertNotContains(self::SAILING_YACHT, $ids);
        $this->assertContains($ids[0], [self::MONSTERA, self::SOURDOUGH, self::MOUNTAIN_BIKE, self::ESPRESSO]);
    }

    /**
     * The similarity of the kNN query is returned next to the score of the whole query, named after the field. Only
     * the presence and the range of the values are checked, not their order.
     */
    public function testTheSimilarityOfKnnQueriesIsPartOfTheMetadata(): void
    {
        $knnStep = self::knnStep(10);
        $knnStep['query'] = ['bool' => ['should' => [
            $knnStep['query'],
            ['knn' => ['field' => 'descriptionEmbedding', 'query_vector' => '{{ stepResults[0].vector }}', 'num_candidates' => 10, '_name' => 'named']],
        ]]];
        $response = $this->search([self::embeddingStep(self::ESPRESSO_TEXT), $knnStep]);

        $this->assertIsSearchResultResponse($response);
        $elements = $this->getBody($response)['results']['elements'];
        $this->assertNotEmpty($elements);
        foreach ($elements as $element) {
            $matchedQueries = $element['metadata']['matchedQueries'];
            $this->assertEqualsCanonicalizing(['descriptionEmbedding', 'named'], array_keys($matchedQueries));
            foreach ($matchedQueries as $similarity) {
                $this->assertIsNumeric($similarity);
                $this->assertGreaterThanOrEqual(0, $similarity);
                $this->assertLessThanOrEqual(1, $similarity);
            }
        }
    }

    public function testTheVectorIsHiddenInElementResponses(): void
    {
        $response = $this->runGetRequest('/'.self::ESPRESSO, self::TOKEN);

        $this->assertIsNodeResponse($response, 'KnowledgeArticle');
        $this->assertArrayNotHasKey('descriptionEmbedding', $this->getBody($response)['data']);
    }

    public function testManagedVectorsCanNotBeWritten(): void
    {
        $response = $this->runPatchRequest('/'.self::ESPRESSO, self::TOKEN, ['descriptionEmbedding' => array_fill(0, 384, 0.1)]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("is managed by the embedding provider 'test'", $this->getBody($response)['detail']);
    }
}
