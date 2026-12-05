<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Search;

use App\Antlr\CypherPathSubsetGrammar;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client400MissingPropertyExceptionFactory;
use App\Service\Search\ElasticsearchForbiddenFeatureCheckService;
use App\Service\Search\ElasticsearchQueryDefinitionService;
use App\Service\Search\SavedSearchQueryValidationService;
use App\Service\Search\SearchPipelineService;
use App\Service\SearchStepFailureService;
use App\Type\SearchStepType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SavedSearchQueryValidationService::class)]
class SavedSearchQueryValidationServiceTest extends TestCase
{
    private function buildService(?CypherPathSubsetGrammar $grammar = null): SavedSearchQueryValidationService
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://mock.dev/error');
        $badContent = new Client400BadContentExceptionFactory($urlGenerator);

        return new SavedSearchQueryValidationService(
            new SearchPipelineService(
                $this->createStub(EventDispatcherInterface::class),
                $this->createStub(SearchStepFailureService::class),
                $badContent,
                new Client400MissingPropertyExceptionFactory($urlGenerator),
            ),
            new ElasticsearchQueryDefinitionService(new ElasticsearchForbiddenFeatureCheckService($badContent), $badContent),
            $grammar ?? $this->createStub(CypherPathSubsetGrammar::class),
            $badContent,
        );
    }

    public function testValidQueryIsParsed(): void
    {
        $pipeline = $this->buildService()->validate([
            'steps' => [
                ['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['match' => ['name' => '{{term}}']]],
                ['type' => 'element-hydration'],
            ],
            'parameters' => ['term' => 'lily'],
        ]);

        $this->assertSame(['term' => 'lily'], $pipeline['parameters']);
        $this->assertSame(SearchStepType::ELASTICSEARCH_QUERY_DSL_MIXIN, $pipeline['steps'][0]['type']);
        $this->assertSame(SearchStepType::ELEMENT_HYDRATION, $pipeline['steps'][1]['type']);
    }

    public function testCypherQueryIsCheckedByTheGrammar(): void
    {
        $grammar = $this->createMock(CypherPathSubsetGrammar::class);
        $grammar->expects($this->once())->method('prepareQuery')->with('MATCH path=() RETURN path')->willReturn('MATCH path=() RETURN path');

        $pipeline = $this->buildService($grammar)->validate(['steps' => [['type' => 'cypher-path-subset', 'query' => 'MATCH path=() RETURN path']]]);

        $this->assertCount(1, $pipeline['steps']);
    }

    public function testTextEmbeddingWithAnExpression(): void
    {
        $pipeline = $this->buildService()->validate(['steps' => [['type' => 'text-embedding', 'query' => '{{ text }}', 'parameters' => ['provider' => 'test']]]]);
        $this->assertSame(SearchStepType::TEXT_EMBEDDING, $pipeline['steps'][0]['type']);
    }

    public function testHydrationWithElementIdsAsFirstStep(): void
    {
        $pipeline = $this->buildService()->validate(['steps' => [['type' => 'element-hydration', 'query' => ['elementIds' => '{{ids}}']]]]);

        $this->assertSame([], $pipeline['parameters']);
    }

    #[DataProvider('invalidQueriesProvider')]
    public function testInvalidQueriesAreRejected(mixed $query, string $expectedDetailPart): void
    {
        try {
            $this->buildService()->validate($query);
            $this->fail('Expected the query to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString($expectedDetailPart, $exception->getDetail());
        }
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidQueriesProvider(): iterable
    {
        yield 'string' => ['MATCH', "'query'"];
        yield 'list' => [[['type' => 'element-hydration']], "'query'"];
        yield 'unknown property' => [['steps' => [], 'limit' => 1], "Unknown property 'limit'"];
        yield 'no steps' => [['steps' => []], 'at least one step'];
        yield 'unknown step property' => [['steps' => [['type' => 'element-hydration', 'query' => ['elementIds' => []], 'x' => 1]]], "Unknown property 'x' in 'query.steps[0]'"];
        yield 'hydration as first step without ids' => [['steps' => [['type' => 'element-hydration']]], "'query.steps[0].query'"];
        yield 'hydration with query without ids' => [['steps' => [['type' => 'element-hydration', 'query' => []]]], "'query.steps[0].query'"];
        yield 'cypher query is not a string' => [['steps' => [['type' => 'cypher-path-subset', 'query' => ['a']]]], "'query.steps[0].query'"];
        yield 'cypher query is empty' => [['steps' => [['type' => 'cypher-path-subset', 'query' => ' ']]], "'query.steps[0].query'"];
        yield 'text embedding without text' => [['steps' => [['type' => 'text-embedding', 'query' => null]]], "'query.steps[0].query'"];
        yield 'text embedding with an empty text' => [['steps' => [['type' => 'text-embedding', 'query' => '']]], "'query.steps[0].query'"];
        yield 'elasticsearch query is not an object' => [['steps' => [['type' => 'elasticsearch-query-dsl-mixin', 'query' => 'a']]], "'query.steps[0].query'"];
        yield 'elasticsearch query with script' => [['steps' => [['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['script' => ['script' => 'x']]]]], 'script'];
    }
}
