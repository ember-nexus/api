<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Element;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class GetElementAccessTest extends BaseRequestTestCase
{
    private const string TOKEN_ALICE = 'secret-token:m645AtdO7nx1vOhLE5DPxA';
    private const string TOKEN_VIEWER = 'secret-token:W3cRRAvdCaj01VcmKL36fQ';
    private const string ANONYMOUS = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';
    private const string ALICE = '02IiNr0GPCDq6KfeDDF2xpddEIw4o60H70HI6';
    private const string VIEWER = '02IiNr0GPCDq6LhrEqKZGZSqVv0utssJw3uo0';
    private const string BOB = '02IiNr0GPCDq6MkGxMyqwlXNGinOuJCHfGH92';
    private const string CAROL = '02IiNr0GPCDq6OJKOIO6ZGZ3NjtlBETggEGfz';
    private const string EVE = '02IiNr0GPCDq6PLKOMruXdF8I0LcZlXd2hEjT';
    private const string EDITORS = '02IiNr0GPCDq6QOyrnRIQQxXDq3l3RPKTUZ2k';
    private const string OUTER = '02IiNr0GPCDq6RQgOMXM0ot8QAjbPDmbGk4iI';
    private const string SECOND = '02IiNr0GPCDq6SSGN16eVCmOXrsXrF77dncnq';
    private const string SECRET = '02IiNr0GPCDq6TV37sI4L5M4YdHg2cSQbqzuG';
    private const string TEAM = '02IiNr0GPCDq6UYODMVX65bOrReYMg2Wfs5v7';
    private const string OWNER_ONLY = '02IiNr0GPCDq6aEZTR77WAXksL86pwIiaWoYf';
    private const string SHARED = '02IiNr0GPCDq6bIfaIK7rt5QIXdCSXQN3YgMt';
    private const string NESTED = '02IiNr0GPCDq6cK2ep9sA7HlHnFx8oWFQtP0r';
    private const string HIDDEN = '02IiNr0GPCDq6dLfaTxNeumuPd9vv7xsy4ajv';
    private const string CONDITIONAL = '02IiNr0GPCDq6i2dAl3wrxT2cYeNrziiCaeQT';
    private const string PUBLIC = '02IiNr0GPCDq6eOJ200PaMv4powZBZUqwbuqE';
    private const string DOC_A = '02IiNr0GPCDq6fwSHhWQJtdE8nGBnwUnGhHqA';
    private const string DOC_B = '02IiNr0GPCDq6gzf3uCJSCuQ2GtsogV6ROgh0';
    private const string REFERENCE_RELATION = '02IiNr0GPCDq7c4CR6VY68KScJn3mkTPqXlSN';
    private const string GRANT_RELATION = '02IiNr0GPCDq7d6nieRnwADHWmiBUVdbI8NSW';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';
    private const array ACCESS_TYPES = ['read', 'search', 'create', 'update', 'delete', 'govern', 'execute'];

    /**
     * Users which are (transitively) a member of the groups of the scenario.
     */
    private const array MEMBERS = [
        self::EDITORS => [self::BOB, self::CAROL],
        self::OUTER => [self::BOB, self::CAROL],
        self::SECOND => [self::CAROL],
        self::TEAM => [self::CAROL],
        self::SECRET => [self::BOB, self::CAROL, self::EVE],
    ];

    /**
     * @param array<string, list<string>> $expected access types which are not given are only held by alice
     *
     * @return array<string, list<string>> with all access types, ids sorted
     */
    private function expected(array $expected): array
    {
        $access = [];
        foreach (self::ACCESS_TYPES as $accessType) {
            $ids = $expected[$accessType] ?? [self::ALICE];
            sort($ids, SORT_STRING);
            $access[$accessType] = $ids;
        }

        return $access;
    }

    /**
     * @param array<string, list<string>> $expectedAccess
     *
     * @return array<string, mixed>
     */
    private function assertAccess(string $token, string $elementId, array $expectedAccess, bool $expectedPublic = false, string $query = ''): array
    {
        $response = $this->runGetRequest(sprintf('/%s/access%s', $elementId, $query), $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $body = $this->getBody($response);
        $this->assertSame('_ElementAccess', $body['type']);
        $this->assertSame(sprintf('/%s/access%s', $elementId, $query), $body['id']);
        $this->assertSame($elementId, $body['element']);
        $this->assertSame($expectedPublic, $body['public']);
        $this->assertFalse($body['truncated']);
        $this->assertSame(self::ACCESS_TYPES, array_keys($body['access']));
        $this->assertSame($this->expected($expectedAccess), $body['access']);

        $listed = array_values(array_unique(array_merge(...array_values($body['access']))));
        sort($listed, SORT_STRING);
        $principals = array_keys($body['principals']);
        sort($principals, SORT_STRING);
        $this->assertSame($listed, $principals, 'principals contains exactly the listed ids');

        return $body;
    }

    private function nobody(string $accessType, string $principal): array
    {
        $access = array_fill_keys(self::ACCESS_TYPES, []);
        $access[$accessType] = [$principal];

        return $access;
    }

    public function testOwnerOnly(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::OWNER_ONLY, []);
    }

    public function testPrincipalProjection(): void
    {
        $body = $this->assertAccess(self::TOKEN_ALICE, self::PUBLIC, ['read' => [self::ANONYMOUS, self::ALICE]], true);
        $this->assertSame(['type' => 'User', 'name' => 'Alice'], $body['principals'][self::ALICE]);
        $this->assertSame(['type' => 'User', 'name' => 'User', 'anonymous' => true], $body['principals'][self::ANONYMOUS]);
        $body = $this->assertAccess(self::TOKEN_ALICE, self::SHARED, [
            'read' => [self::ALICE, self::VIEWER, self::EDITORS],
            'search' => [self::ALICE, self::EDITORS],
            'update' => [self::ALICE, self::BOB],
        ]);
        $this->assertSame(['type' => 'Group', 'name' => 'Editors'], $body['principals'][self::EDITORS]);
    }

    /**
     * Bob is a member of the group which can read, but only he can update.
     */
    public function testSharedWithGroupAndUser(): void
    {
        foreach ([self::TOKEN_ALICE, self::TOKEN_VIEWER] as $token) {
            $this->assertAccess($token, self::SHARED, [
                'read' => [self::ALICE, self::VIEWER, self::EDITORS],
                'search' => [self::ALICE, self::EDITORS],
                'update' => [self::ALICE, self::BOB],
            ]);
        }
    }

    /**
     * The inner group, and the users which are members of the outer group, are covered by the outer group.
     */
    public function testNestedGroupsAreCoveredByOuterGroup(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::NESTED, ['read' => [self::ALICE, self::OUTER, self::SECOND]]);
    }

    public function testHiddenGroupIsReplacedByItsVisibleMembers(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::HIDDEN, ['read' => [self::ALICE, self::VIEWER, self::SECRET]]);
        // the viewer can not read the group nor the user eve; carol is covered by the team
        $this->assertAccess(self::TOKEN_VIEWER, self::HIDDEN, ['read' => [self::ALICE, self::VIEWER, self::BOB, self::TEAM]]);
    }

    public function testConditionalAccess(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::CONDITIONAL, [
            // only the matching conditions count; editors can update, but through onCreatedByUser only the creator bob does
            'create' => [self::ALICE, self::TEAM],
            'update' => [self::ALICE, self::BOB],
            'delete' => [self::ALICE, self::SECOND],
        ]);
    }

    public function testElementIsUser(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::ALICE, ['read' => [self::ALICE, self::VIEWER]]);
    }

    /**
     * Members of a group can read, search and create in it, but the group itself does not hold update, delete or govern.
     */
    public function testElementIsGroup(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::EDITORS, [
            'read' => [self::ALICE, self::VIEWER, self::EDITORS],
            'search' => [self::ALICE, self::EDITORS],
            'create' => [self::ALICE, self::EDITORS],
        ]);
    }

    public function testElementIsRelation(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::REFERENCE_RELATION, [
            'read' => [self::ALICE, self::EDITORS],
            'update' => [self::ALICE, self::BOB],
            'execute' => [self::ALICE],
        ]);
    }

    public function testElementIsGrantRelation(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::GRANT_RELATION, [
            'read' => [self::ALICE, self::CAROL],
            'update' => [self::ALICE, self::CAROL],
            'delete' => [self::ALICE, self::CAROL],
            'execute' => [self::ALICE],
        ]);
    }

    public function testPrincipalMe(): void
    {
        $this->assertAccess(self::TOKEN_VIEWER, self::SHARED, $this->nobody('read', self::VIEWER), false, '?principal=me');
    }

    public function testPrincipalUser(): void
    {
        $this->assertAccess(self::TOKEN_VIEWER, self::SHARED, [
            'read' => [self::BOB],
            'search' => [self::BOB],
            'create' => [],
            'update' => [self::BOB],
            'delete' => [],
            'govern' => [],
            'execute' => [],
        ], false, '?principal='.self::BOB);
        // through the groups on the way to the outer group
        $this->assertAccess(self::TOKEN_ALICE, self::NESTED, $this->nobody('read', self::BOB), false, '?principal='.self::BOB);
    }

    public function testPrincipalGroup(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::SHARED, [
            'read' => [self::EDITORS],
            'search' => [self::EDITORS],
            'create' => [],
            'update' => [],
            'delete' => [],
            'govern' => [],
            'execute' => [],
        ], false, '?principal='.self::EDITORS);
        // the group is a member of the outer group, which holds the access
        $this->assertAccess(self::TOKEN_ALICE, self::NESTED, $this->nobody('read', self::EDITORS), false, '?principal='.self::EDITORS);
    }

    public function testPrincipalWithoutAccessIsEmpty(): void
    {
        $body = $this->assertAccess(self::TOKEN_ALICE, self::OWNER_ONLY, array_fill_keys(self::ACCESS_TYPES, []), false, '?principal='.self::BOB);
        $this->assertSame([], $body['principals']);
    }

    public function testPublic(): void
    {
        $this->assertAccess(self::TOKEN_ALICE, self::PUBLIC, ['read' => [self::ANONYMOUS, self::ALICE]], true);
        $this->assertAccess(self::TOKEN_ALICE, self::OWNER_ONLY, [], false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function consistencyElements(): array
    {
        return [
            'owner only' => [self::OWNER_ONLY],
            'shared' => [self::SHARED],
            'nested' => [self::NESTED],
            'hidden' => [self::HIDDEN],
            'conditional' => [self::CONDITIONAL],
            'public' => [self::PUBLIC],
            'user' => [self::BOB],
            'group' => [self::EDITORS],
            'reference relation' => [self::REFERENCE_RELATION],
            'grant relation' => [self::GRANT_RELATION],
        ];
    }

    /**
     * For every user which alice can see, the list and the access the user really has must agree: a user has the access if they are listed,
     * or a member of a listed group.
     */
    #[DataProvider('consistencyElements')]
    public function testListIsConsistentWithAccessOfEachUser(string $elementId): void
    {
        $listing = $this->getBody($this->runGetRequest(sprintf('/%s/access', $elementId), self::TOKEN_ALICE));
        foreach ([self::ALICE, self::VIEWER, self::BOB, self::CAROL] as $userId) {
            $single = $this->getBody($this->runGetRequest(sprintf('/%s/access?principal=%s', $elementId, $userId), self::TOKEN_ALICE));
            foreach (self::ACCESS_TYPES as $accessType) {
                $covered = in_array($userId, $listing['access'][$accessType], true);
                foreach ($listing['access'][$accessType] as $listedId) {
                    $covered = $covered || in_array($userId, self::MEMBERS[$listedId] ?? [], true);
                }
                $this->assertSame($covered, [] !== $single['access'][$accessType], sprintf('%s access of user %s to %s', $accessType, $userId, $elementId));
            }
        }
    }

    public function testElementWhichIsNotReadableDoesNotExist(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::NESTED), self::TOKEN_VIEWER), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::REFERENCE_RELATION), self::TOKEN_VIEWER), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::ELEMENT_WHICH_DOES_NOT_EXIST), self::TOKEN_ALICE), 404);
    }

    public function testInvalidPrincipals(): void
    {
        // eve is a user which the viewer can not read
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal=%s', self::SHARED, self::EVE), self::TOKEN_VIEWER), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal=%s', self::SHARED, self::ELEMENT_WHICH_DOES_NOT_EXIST), self::TOKEN_ALICE), 404);
        // neither a user nor a group
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal=%s', self::SHARED, self::OWNER_ONLY), self::TOKEN_ALICE), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal=%s', self::SHARED, self::REFERENCE_RELATION), self::TOKEN_ALICE), 404);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal=notAnId', self::SHARED), self::TOKEN_ALICE), 400);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access?principal[]=a', self::SHARED), self::TOKEN_ALICE), 400);
    }

    public function testInvalidToken(): void
    {
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::SHARED), 'thisTokenDoesNotExist'), 401);
    }

    public function testAnonymousUserCanAskForPublicElements(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access', self::PUBLIC), null);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->getBody($response)['public']);
        $this->assertIsProblemResponse($this->runGetRequest(sprintf('/%s/access', self::OWNER_ONLY), null), 404);
    }
}
