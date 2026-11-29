<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Search;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Saved searches are managed with the ordinary element endpoints, every write to `query` is validated.
 */
class SavedSearchWriteTest extends BaseRequestTestCase
{
    private const string TOKEN_ALICE = 'secret-token:0FRdQiGVBRB3eoUl42crKA';

    /**
     * @return array<string, mixed>
     */
    private static function validQuery(): array
    {
        return [
            'steps' => [
                ['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['match' => ['name' => '{{term}}']]],
                ['type' => 'element-hydration'],
            ],
            'parameters' => ['term' => 'quarterly'],
        ];
    }

    /**
     * @return array<string, array{mixed, string}> invalid query and part of the expected detail
     */
    public static function invalidQueries(): array
    {
        $withStep = static fn (array $step): array => ['steps' => [$step]];

        return [
            'string' => ['select everything', "'query'"],
            'list' => [[['type' => 'element-hydration']], "'query'"],
            'unknown property' => [['steps' => [['type' => 'element-hydration', 'query' => ['elementIds' => []]]], 'limit' => 5], "Unknown property 'limit'"],
            'missing steps' => [['parameters' => []], "'query.steps'"],
            'steps not a list' => [['steps' => 'all'], "'query.steps'"],
            'no steps' => [['steps' => []], 'at least one step'],
            'step not an object' => [['steps' => ['element-hydration']], "'query.steps[0]'"],
            'step without type' => [$withStep(['query' => ['elementIds' => []]]), "'query.steps[0].type'"],
            'unknown step type' => [$withStep(['type' => 'shell']), "'query.steps[0].type'"],
            'unknown step property' => [$withStep(['type' => 'element-hydration', 'query' => ['elementIds' => []], 'limit' => 1]), "Unknown property 'limit'"],
            'parameters not an object' => [['steps' => [['type' => 'element-hydration', 'query' => ['elementIds' => []]]], 'parameters' => 'term'], "'query.parameters'"],
            'step parameters not an object' => [$withStep(['type' => 'element-hydration', 'query' => ['elementIds' => []], 'parameters' => 3]), "'query.steps[0].parameters'"],
            'hydration without previous step' => [$withStep(['type' => 'element-hydration']), "'query.steps[0].query'"],
            'hydration without ids' => [$withStep(['type' => 'element-hydration', 'query' => ['limit' => 3]]), "'query.steps[0].query'"],
            'cypher query is not a string' => [$withStep(['type' => 'cypher-path-subset', 'query' => ['MATCH path=()-[]-() RETURN path']]), "'query.steps[0].query'"],
            'cypher query with syntax error' => [$withStep(['type' => 'cypher-path-subset', 'query' => 'MATCH path=( RETURN']), ''],
            'cypher query which writes' => [$withStep(['type' => 'cypher-path-subset', 'query' => 'MATCH path=(n) DETACH DELETE n RETURN path']), ''],
            'elasticsearch query is not an object' => [$withStep(['type' => 'elasticsearch-query-dsl-mixin', 'query' => 'name:plant']), "'query.steps[0].query'"],
            'elasticsearch query with a script' => [$withStep(['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['script' => ['script' => 'true']]]), 'script'],
        ];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueryIsRejectedOnCreate(mixed $query, string $expectedDetail): void
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, ['type' => 'SavedSearch', 'data' => ['name' => 'Invalid', 'query' => $query]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString($expectedDetail, $this->getBody($response)['detail']);
    }

    public function testValidQueryIsStoredAsIs(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, ['type' => 'SavedSearch', 'data' => ['name' => 'Valid', 'color' => 'blue', 'query' => self::validQuery()]]);
        $this->assertIsCreatedResponse($response);
        $id = $this->getUuidFromLocation($response);

        $node = $this->getBody($this->runGetRequest(sprintf('/%s', $id), self::TOKEN_ALICE));
        $this->assertSame('SavedSearch', $node['type']);
        $this->assertSame(self::validQuery(), $node['data']['query']);
        // everything else is free user data
        $this->assertSame('blue', $node['data']['color']);
    }

    public function testSavedSearchWithoutQueryCanBeCreatedButNotRun(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, ['type' => 'SavedSearch', 'data' => ['name' => 'Draft']]);
        $this->assertIsCreatedResponse($response);
        $id = $this->getUuidFromLocation($response);

        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/search/%s', $id), self::TOKEN_ALICE, []), 400);
    }

    public function testQueryIsValidatedOnPatchAndPut(): void
    {
        $id = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN_ALICE, ['type' => 'SavedSearch', 'data' => ['name' => 'Valid', 'query' => self::validQuery()]]));

        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/%s', $id), self::TOKEN_ALICE, ['query' => ['steps' => [['type' => 'shell']]]]), 400);
        $this->assertIsProblemResponse($this->runPutRequest(sprintf('/%s', $id), self::TOKEN_ALICE, ['name' => 'Valid', 'query' => 'MATCH']), 400);
        // the invalid writes changed nothing
        $this->assertSame(self::validQuery(), $this->getBody($this->runGetRequest(sprintf('/%s', $id), self::TOKEN_ALICE))['data']['query']);

        $changed = self::validQuery();
        $changed['parameters']['term'] = 'annual';
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $id), self::TOKEN_ALICE, ['query' => $changed])->getStatusCode());
        $this->assertSame($changed, $this->getBody($this->runGetRequest(sprintf('/%s', $id), self::TOKEN_ALICE))['data']['query']);

        // changing other properties does not touch the query
        $this->assertSame(204, $this->runPatchRequest(sprintf('/%s', $id), self::TOKEN_ALICE, ['name' => 'Renamed'])->getStatusCode());
        $this->assertSame($changed, $this->getBody($this->runGetRequest(sprintf('/%s', $id), self::TOKEN_ALICE))['data']['query']);
    }

    public function testOtherTypesMayUseQueryAsFreeProperty(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, ['type' => 'Data', 'data' => ['name' => 'Not a saved search', 'query' => 'anything']]);

        $this->assertIsCreatedResponse($response);
    }
}
