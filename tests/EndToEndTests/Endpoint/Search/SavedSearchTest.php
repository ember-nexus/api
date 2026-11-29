<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Search;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * `POST /search/<uuid>` and `HAS_EXECUTE_ACCESS`, on the scenario `endpoint.search.postSavedSearch` of the reference
 * dataset:
 *
 * - alice owns everything: the saved searches `reports`, `hidden` and `outdated` and the three quarterly reports,
 * - bob may only run `hidden`, but not read it, and may search and read the first report,
 * - carol may only read `reports`, but not run it,
 * - erin is a member of the group `executors`, which may run and read `reports` and search and read the second report,
 * - dave has no access at all.
 *
 * The tests only add elements of their own, so they can be run repeatedly.
 */
class SavedSearchTest extends BaseRequestTestCase
{
    private const string TOKEN_ALICE = 'secret-token:0FRdQiGVBRB3eoUl42crKA';
    private const string TOKEN_BOB = 'secret-token:Qlp6che6ZV3Rc8Hwf0D5UQ';
    private const string TOKEN_CAROL = 'secret-token:czXeHz8WRFd2GNFzgwrkgQ';
    private const string TOKEN_DAVE = 'secret-token:lPAExnfEQBeGe9N3VKWSqQ';
    private const string TOKEN_ERIN = 'secret-token:qL70zVy6YT4VnOWMIGLQrg';
    private const string BOB = '02IiNr0GPCxzIMZp7tYjID6M9yLi1iW3FMBLw';
    private const string DAVE = '02IiNr0GPCxzIN6WPBtdizyndBW7TzJEUl0WB';
    private const string REPORTS = '02IiNr0GPCxzIN6hmvSLRX0Rd8SeJCE6GcOJw';
    private const string HIDDEN = '02IiNr0GPCxzIN6MBCVarijiwsZnovxnRLwTk';
    private const string PUBLIC_SEARCH = '02IiNr0GPCz9FgGjfwMZZWH3qkdK79K2KS9UH';
    private const string OUTDATED = '02IiNr0GPCxzIN5kCG205oyqtkso1wkWvjptj';
    private const string REPORT_A = '02IiNr0GPCxzIN70epBm17I5DESJInjrq8kap';
    private const string REPORT_B = '02IiNr0GPCxzIN7fcgG5BuqZJi30Pcu4LtxB5';
    private const string REPORT_C = '02IiNr0GPCxzIN7ObvIAURy9qC7a3fucP3cnk';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';

    /**
     * @return array<string, mixed>
     */
    private static function pipeline(string $term = 'quarterly'): array
    {
        return [
            'steps' => [
                [
                    'type' => 'elasticsearch-query-dsl-mixin',
                    'query' => ['match' => ['name' => '{{term}}']],
                    'parameters' => ['nodeTypes' => ['Data']],
                ],
                ['type' => 'element-hydration'],
            ],
            'parameters' => ['term' => $term],
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createSavedSearch(array $query, string $name = 'Saved search'): string
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, [
            'type' => 'SavedSearch',
            'data' => ['name' => $name, 'query' => $query],
        ]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function grant(string $type, string $userId, string $elementId, array $data = [], string $token = self::TOKEN_ALICE): string
    {
        $response = $this->runPostRequest('/', $token, ['type' => $type, 'start' => $userId, 'end' => $elementId, 'data' => $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function revoke(string $relationId): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $relationId), self::TOKEN_ALICE));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function runSavedSearch(string $id, ?string $token, array $body = []): ResponseInterface
    {
        return $this->runPostRequest(sprintf('/search/%s', $id), $token, $body);
    }

    /**
     * @return list<string> sorted ids of the elements of the result
     */
    private function getResultIds(ResponseInterface $response): array
    {
        $this->assertIsSearchResultResponse($response);
        $ids = array_map(static fn (array $element): string => $element['id'], $this->getBody($response)['results']);
        sort($ids);

        return $ids;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function testOwnerRunsSavedSearch(): void
    {
        $response = $this->runSavedSearch(self::REPORTS, self::TOKEN_ALICE);

        $this->assertSame(self::sorted([self::REPORT_A, self::REPORT_B, self::REPORT_C]), $this->getResultIds($response));
        $this->assertArrayNotHasKey('debug', $this->getBody($response));
    }

    public function testRunsWithPermissionsOfCaller(): void
    {
        // the same kind of pipeline finds what the caller is allowed to search, not what the author can search
        $this->assertSame([self::REPORT_A], $this->getResultIds($this->runSavedSearch(self::HIDDEN, self::TOKEN_BOB)));
        $this->assertSame([self::REPORT_B], $this->getResultIds($this->runSavedSearch(self::REPORTS, self::TOKEN_ERIN)));
    }

    public function testExecuteAccessIsInheritedThroughGroups(): void
    {
        $this->assertIsSearchResultResponse($this->runSavedSearch(self::REPORTS, self::TOKEN_ERIN));
    }

    public function testRunningWithoutBodyIsAllowed(): void
    {
        $response = $this->runRequest('POST', sprintf('/search/%s', self::REPORTS), self::TOKEN_ALICE);

        $this->assertIsSearchResultResponse($response);
    }

    public function testReadAccessIsNotEnoughToRun(): void
    {
        $response = $this->runSavedSearch(self::REPORTS, self::TOKEN_CAROL);

        $this->assertIsProblemResponse($response, 403);
    }

    public function testNoAccessAtAllLooksLikeNotExisting(): void
    {
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORTS, self::TOKEN_DAVE), 404);
        $this->assertIsProblemResponse($this->runSavedSearch(self::ELEMENT_WHICH_DOES_NOT_EXIST, self::TOKEN_ALICE), 404);
        // not executable
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORT_A, self::TOKEN_ALICE), 404);
        // the node of a user is not a saved search either
        $this->assertIsProblemResponse($this->runSavedSearch(self::DAVE, self::TOKEN_DAVE), 404);
    }

    public function testInvalidTokenIsRejected(): void
    {
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORTS, 'thisTokenDoesNotExist'), 401);
    }

    public function testExecuteAccessIsIndependentOfReadAccess(): void
    {
        $this->assertIsSearchResultResponse($this->runSavedSearch(self::HIDDEN, self::TOKEN_BOB));

        // bob can run the search, but it does not exist for him otherwise
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s', self::HIDDEN), self::TOKEN_BOB), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::HIDDEN), self::TOKEN_BOB), 404);
    }

    public function testDebugIsOnlyAvailableWithReadAccess(): void
    {
        $withRead = $this->getBody($this->runSavedSearch(self::REPORTS, self::TOKEN_ERIN, ['debug' => true]));
        $this->assertArrayHasKey('debug', $withRead);
        $this->assertSame('quarterly', $withRead['debug'][0]['input']['parameters']['term']);

        $withoutRead = $this->getBody($this->runSavedSearch(self::HIDDEN, self::TOKEN_BOB, ['debug' => true]));
        $this->assertArrayNotHasKey('debug', $withoutRead);
        $this->assertStringNotContainsString('match', (string) json_encode($withoutRead));
    }

    public function testStepsCanNotBeSent(): void
    {
        $response = $this->runSavedSearch(self::REPORTS, self::TOKEN_ALICE, ['steps' => [['type' => 'element-hydration']]]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('steps', $this->getBody($response)['detail']);
    }

    public function testBodyIsChecked(): void
    {
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORTS, self::TOKEN_ALICE, ['debug' => 'yes']), 400);
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORTS, self::TOKEN_ALICE, ['parameters' => 'term']), 400);
    }

    public function testCallersOverrideStoredParametersAndStepParametersStayFixed(): void
    {
        $this->assertSame([self::REPORT_B], $this->getResultIds($this->runSavedSearch(self::REPORTS, self::TOKEN_ALICE, ['parameters' => ['term' => 'beta']])));

        $query = self::pipeline('alpha');
        $query['steps'][0]['parameters']['term'] = 'gamma';
        $fixed = $this->createSavedSearch($query);
        $this->assertSame([self::REPORT_C], $this->getResultIds($this->runSavedSearch($fixed, self::TOKEN_ALICE)));
        $this->assertSame([self::REPORT_C], $this->getResultIds($this->runSavedSearch($fixed, self::TOKEN_ALICE, ['parameters' => ['term' => 'beta']])));
    }

    public function testQueryIsValidatedBeforeEveryRun(): void
    {
        // the stored query was valid when it was saved, but is not anymore
        $response = $this->runSavedSearch(self::OUTDATED, self::TOKEN_ALICE);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('steps[0].type', $this->getBody($response)['detail']);
    }

    public function testFailuresDoNotRevealTheQueryWithoutReadAccess(): void
    {
        $query = self::pipeline();
        $query['steps'][0]['query'] = ['match' => ['name' => '{{this.does.not.exist.0 + "x" * 2}}']];
        $failing = $this->createSavedSearch($query);
        $grantId = $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $failing);

        $withRead = $this->runSavedSearch($failing, self::TOKEN_ALICE);
        $this->assertIsProblemResponse($withRead, 400);

        $withoutRead = $this->runSavedSearch($failing, self::TOKEN_BOB);
        $this->assertIsProblemResponse($withoutRead, 400);
        $body = $this->getBody($withoutRead);
        $this->assertSame('Search step 1 (type elasticsearch-query-dsl-mixin) failed.', $body['detail']);
        foreach (['debug', 'failedStep', 'expressionError'] as $property) {
            $this->assertArrayNotHasKey($property, $body);
        }
        $this->assertStringNotContainsString('this.does.not.exist', (string) $withoutRead->getBody());

        $this->revoke($grantId);
    }

    public function testGrantingAndRevokingExecuteAccess(): void
    {
        $id = $this->createSavedSearch(self::pipeline());
        $this->assertIsProblemResponse($this->runSavedSearch($id, self::TOKEN_BOB), 404);

        $grantId = $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $id);
        $this->assertIsSearchResultResponse($this->runSavedSearch($id, self::TOKEN_BOB));
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s', $id), self::TOKEN_BOB), 404);

        $this->revoke($grantId);
        $this->assertIsProblemResponse($this->runSavedSearch($id, self::TOKEN_BOB), 404);
    }

    public function testConditionalExecuteAccess(): void
    {
        $id = $this->createSavedSearch(self::pipeline());

        $mismatching = $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $id, ['onLabel' => 'Data']);
        $this->assertIsProblemResponse($this->runSavedSearch($id, self::TOKEN_BOB), 404);
        $this->revoke($mismatching);

        $matching = $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $id, ['onLabel' => 'SavedSearch']);
        $this->assertIsSearchResultResponse($this->runSavedSearch($id, self::TOKEN_BOB));
        $this->revoke($matching);
    }

    public function testPublicSavedSearch(): void
    {
        // the anonymous user holds execute access, but neither read nor search access
        $this->assertSame([], $this->getResultIds($this->runSavedSearch(self::PUBLIC_SEARCH, null)));
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s', self::PUBLIC_SEARCH), null), 404);
        // other searches stay hidden
        $this->assertIsProblemResponse($this->runSavedSearch(self::REPORTS, null), 404);

        // authenticated users get the results they are allowed to search for, independent of the public access
        $this->assertSame(self::sorted([self::REPORT_A, self::REPORT_B, self::REPORT_C]), $this->getResultIds($this->runSavedSearch(self::PUBLIC_SEARCH, self::TOKEN_ALICE)));
    }

    public function testExecuteAccessCanOnlyBeHandedOutByGovernors(): void
    {
        $id = $this->createSavedSearch(self::pipeline());
        $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $id);

        // bob may run it, but neither govern it nor hand out what he holds
        $response = $this->runPostRequest('/', self::TOKEN_BOB, ['type' => 'HAS_EXECUTE_ACCESS', 'start' => self::DAVE, 'end' => $id]);
        $this->assertIsProblemResponse($response, 404);
    }

    public function testExecuteAccessIsListedInElementAccess(): void
    {
        $id = $this->createSavedSearch(self::pipeline());
        $grantId = $this->grant('HAS_EXECUTE_ACCESS', self::BOB, $id);

        $access = $this->getBody($this->runGetRequest(sprintf('/%s/access', $id), self::TOKEN_ALICE))['access'];
        $this->assertContains(self::BOB, $access['execute']);
        $this->assertNotContains(self::BOB, $access['read']);

        $this->revoke($grantId);
    }

    public function testQueryIsNotSearchable(): void
    {
        $name = 'Searchable name '.bin2hex(random_bytes(6));
        $this->createSavedSearch(self::pipeline(), $name);

        $found = false;
        for ($attempt = 0; $attempt < 30 && !$found; ++$attempt) {
            $response = $this->runPostRequest('/search', self::TOKEN_ALICE, ['steps' => [[
                'type' => 'elasticsearch-query-dsl-mixin',
                'query' => ['match_phrase' => ['name' => $name]],
                'parameters' => ['nodeTypes' => ['SavedSearch']],
            ]]]);
            $found = [] !== $this->getBody($response)['results']['elements'];
            if (!$found) {
                usleep(500_000);
            }
        }
        $this->assertTrue($found, 'The saved search should be indexed.');

        $response = $this->runPostRequest('/search', self::TOKEN_ALICE, ['steps' => [[
            'type' => 'elasticsearch-query-dsl-mixin',
            'query' => ['exists' => ['field' => 'query.parameters.term']],
            'parameters' => ['nodeTypes' => ['SavedSearch']],
        ]]]);
        $this->assertSame([], $this->getBody($response)['results']['elements']);
    }
}
