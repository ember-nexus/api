<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\User;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * `user.manage` and `group.manage` let administrators read and search all `User` and `Group` nodes, regardless of the
 * graph: the explicit exception to "roles never grant access to elements". The admin of the reference dataset holds
 * the role admin (`*`), so the capabilities depend only on the token.
 */
class ManageCapabilitiesTest extends BaseRequestTestCase
{
    use UserRolesTestTrait;

    private const int INDEXING_TIMEOUT_IN_SECONDS = 10;

    /**
     * @return array{id: string, email: string, token: string}
     */
    private function registerTestUser(string $prefix): array
    {
        $email = sprintf('%s-%s@manage.user.endpoint.localhost.dev', $prefix, bin2hex(random_bytes(5)));
        $response = $this->runPostRequest('/register', null, ['type' => 'User', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertIsCreatedResponse($response);

        return ['id' => $this->getUuidFromLocation($response), 'email' => $email, 'token' => $this->createTokenWithCapabilities($email, [])];
    }

    private function createTestElement(string $token, array $body): string
    {
        $response = $this->runPostRequest('/', $token, $body);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->getUuidFromLocation($response);
    }

    private function tokenWith(array $capabilities): string
    {
        return $this->createTokenWithCapabilities(self::ADMIN_EMAIL, $capabilities);
    }

    /**
     * Search documents are written asynchronously, so the search is repeated until it finds the element.
     *
     * @return list<string> ids of the found elements, empty if nothing was found until the timeout
     */
    private function searchByEmail(string $token, string $email, bool $expectHit): array
    {
        $deadline = time() + self::INDEXING_TIMEOUT_IN_SECONDS;
        do {
            $response = $this->runPostRequest('/search', $token, ['steps' => [
                ['type' => 'elasticsearch-query-dsl-mixin', 'query' => ['match_phrase' => ['email' => $email]], 'parameters' => ['nodeTypes' => ['User']]],
                ['type' => 'element-hydration'],
            ]]);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $ids = array_column($this->getBody($response)['results'] ?? [], 'id');
            if (!$expectHit || [] !== $ids) {
                return $ids;
            }
            usleep(250_000);
        } while (time() < $deadline);

        return [];
    }

    /**
     * @return list<string> ids of the elements of the returned paths
     */
    private function cypherPathSearch(string $token, string $nodeId): array
    {
        $response = $this->runPostRequest('/search', $token, ['steps' => [
            ['type' => 'cypher-path-subset', 'query' => 'MATCH path=(n {id: $id}) RETURN path', 'parameters' => ['id' => $nodeId]],
            ['type' => 'element-hydration'],
        ]]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_column($this->getBody($response)['results'] ?? [], 'id');
    }

    public function testWithoutTheCapabilityOtherUsersStayInvisible(): void
    {
        $target = $this->registerTestUser('invisible');

        // a user without any role, and the admin whose token does not carry the capability
        foreach ([$this->registerTestUser('plain')['token'], $this->tokenWith([])] as $token) {
            $this->assertIsProblemResponse($this->runGetRequest('/'.$target['id'], $token), 404);
        }
    }

    public function testUserManageReadsAndSearchesAllUsers(): void
    {
        $target = $this->registerTestUser('managed');
        $token = $this->tokenWith(['user.manage']);

        $response = $this->runGetRequest('/'.$target['id'], $token);
        $this->assertIsNodeResponse($response, 'User');
        $data = $this->getBody($response)['data'];
        $this->assertSame([], array_values(array_filter(array_keys($data), static fn (string $name): bool => str_starts_with($name, '_'))), 'internal properties stay hidden');

        $this->assertSame([$target['id']], $this->searchByEmail($token, $target['email'], true), 'Elasticsearch');
        // the document exists now, without the capability on the token the search does not find it
        $this->assertSame([], $this->searchByEmail($this->tokenWith([]), $target['email'], false));
        $this->assertSame([], $this->cypherPathSearch($this->tokenWith([]), $target['id']));
        $this->assertContains($target['id'], $this->cypherPathSearch($token, $target['id']), 'Cypher path query');
    }

    public function testUserManageDoesNotCoverTokensChildrenOrWrites(): void
    {
        $target = $this->registerTestUser('covered');
        $childId = $this->createTestElement($target['token'], ['type' => 'Data', 'data' => ['name' => 'private']]);
        $tokenId = $this->getBody($this->runGetRequest('/token', $target['token']))['id'] ?? null;
        $token = $this->tokenWith(['user.manage']);

        $this->assertIsProblemResponse($this->runGetRequest('/'.$childId, $token), 404);
        $this->assertSame([], $this->cypherPathSearch($token, $childId));
        if (is_string($tokenId)) {
            $this->assertIsProblemResponse($this->runGetRequest('/'.$tokenId, $token), 404);
        }
        $children = $this->getBody($this->runGetRequest(sprintf('/%s/children', $target['id']), $token));
        $this->assertSame([], $children['nodes'], 'the data which a user owns is not covered');
        // read only: the user is visible, so a write is forbidden instead of not found
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$target['id'], $token, ['name' => 'changed']), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest('/'.$target['id'], $token), 403);
    }

    public function testGroupManageReadsAllGroupsAndBothCapabilitiesRevealMemberships(): void
    {
        $owner = $this->registerTestUser('group-owner');
        $groupId = $this->createTestElement($owner['token'], ['type' => 'Group', 'data' => ['name' => 'managed group']]);
        $membershipId = $this->createTestElement($owner['token'], ['type' => 'IS_IN_GROUP', 'start' => $owner['id'], 'end' => $groupId, 'data' => []]);

        $this->assertIsProblemResponse($this->runGetRequest('/'.$groupId, $this->tokenWith([])), 404);
        $this->assertIsNodeResponse($this->runGetRequest('/'.$groupId, $this->tokenWith(['group.manage'])), 'Group');
        // user.manage covers users only
        $this->assertIsProblemResponse($this->runGetRequest('/'.$groupId, $this->tokenWith(['user.manage'])), 404);

        // a relation is readable once both of its nodes are: with both capabilities the memberships become visible
        $this->assertIsProblemResponse($this->runGetRequest('/'.$membershipId, $this->tokenWith(['user.manage'])), 404);
        $this->assertIsProblemResponse($this->runGetRequest('/'.$membershipId, $this->tokenWith(['group.manage'])), 404);
        $both = $this->tokenWith(['user.manage', 'group.manage']);
        $this->assertIsRelationResponse($this->runGetRequest('/'.$membershipId, $both), 'IS_IN_GROUP');
        $this->assertContains($membershipId, $this->membershipPath($both, $owner['id']));
        $this->assertSame([], $this->membershipPath($this->tokenWith(['user.manage']), $owner['id']));
    }

    /**
     * @return list<string>
     */
    private function membershipPath(string $token, string $userId): array
    {
        $response = $this->runPostRequest('/search', $token, ['steps' => [
            ['type' => 'cypher-path-subset', 'query' => 'MATCH path=(u:User {id: $id})-[:IS_IN_GROUP]->(g:Group) RETURN path', 'parameters' => ['id' => $userId]],
            ['type' => 'element-hydration'],
        ]]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_column($this->getBody($response)['results'] ?? [], 'id');
    }
}
