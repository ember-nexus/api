<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AuditFindings;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Audit findings about relations which change what other relations mean:
 *
 * - `HAS_STATE` decides which `onState` grants apply to an element and everything it owns. Group members have CREATE
 *   access to the group and everything it owns, which used to be enough to move all of it into another state.
 * - Tokens act as the user who owns them. Moving a token to another user's node, by someone who may create relations
 *   on that user's node, turned a harmless CREATE access into impersonation.
 */
class StateAndTokenRelationGuardTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    /**
     * @return array{owner: array{id: string, email: string, token: string}, member: array{id: string, email: string, token: string}, group: string, state: string}
     */
    private function groupWithMember(): array
    {
        $owner = $this->registerUser('state-owner');
        $member = $this->registerUser('state-member');
        $group = $this->createNodeAs($owner['token'], 'Group', 'group');
        $this->grantInGraph('IS_IN_GROUP', $member['id'], $group);
        $state = $this->createNodeAs($member['token'], 'State', 'draft');

        return ['owner' => $owner, 'member' => $member, 'group' => $group, 'state' => $state];
    }

    public function testGroupMembersCanCreateInTheGroup(): void
    {
        $setup = $this->groupWithMember();

        $response = $this->runPostRequest('/'.$setup['group'], $setup['member']['token'], ['type' => 'Data', 'data' => ['name' => 'x']]);

        $this->assertSame(201, $response->getStatusCode(), 'precondition: membership gives CREATE access to the group');
    }

    public function testGroupMemberCanNotSetTheStateOfTheGroup(): void
    {
        $setup = $this->groupWithMember();

        $response = $this->runPostRequest('/', $setup['member']['token'], ['type' => 'HAS_STATE', 'start' => $setup['group'], 'end' => $setup['state']]);

        $this->assertSame(403, $response->getStatusCode(), 'a member moved everything the group owns into another state');
        $this->assertSame(0, $this->countRelationsInGraph('HAS_STATE', $setup['group'], $setup['state']));
    }

    public function testUserWithOnlyCreateAccessCanNotSetTheStateOfAnElement(): void
    {
        $setup = $this->groupWithMember();
        $element = $this->createNodeAs($setup['owner']['token'], 'Data', 'element');
        $this->grantInGraph('HAS_READ_ACCESS', $setup['member']['id'], $element);
        $this->grantInGraph('HAS_CREATE_ACCESS', $setup['member']['id'], $element);

        $response = $this->runPostRequest('/', $setup['member']['token'], ['type' => 'HAS_STATE', 'start' => $element, 'end' => $setup['state']]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, $this->countRelationsInGraph('HAS_STATE', $element, $setup['state']));
    }

    public function testOwnerCanSetTheStateOfTheirElements(): void
    {
        $setup = $this->groupWithMember();

        $response = $this->runPostRequest('/', $setup['owner']['token'], ['type' => 'HAS_STATE', 'start' => $setup['group'], 'end' => $this->createNodeAs($setup['owner']['token'], 'State', 'published')]);

        $this->assertSame(201, $response->getStatusCode());
    }

    /**
     * Somebody else may read the posts of the group's forum while they are published. A member of the group, who has
     * no business publishing, must not be able to do it by setting the state of the group.
     */
    public function testMemberCanNotPublishByMovingTheGroupIntoAState(): void
    {
        $setup = $this->groupWithMember();
        $forum = $this->createNodeAs($setup['owner']['token'], 'Forum', 'forum', '/'.$setup['group']);
        $post = $this->createNodeAs($setup['owner']['token'], 'Data', 'post', '/'.$forum);
        $reader = $this->registerUser('state-reader');
        $this->grantInGraph('HAS_READ_ACCESS', $reader['id'], $forum, ['onState' => $setup['state']]);
        $this->assertContains($this->runGetRequest('/'.$post, $reader['token'])->getStatusCode(), [403, 404], 'precondition: the post is not published yet');

        $this->runPostRequest('/', $setup['member']['token'], ['type' => 'HAS_STATE', 'start' => $setup['group'], 'end' => $setup['state']]);

        $this->assertContains($this->runGetRequest('/'.$post, $reader['token'])->getStatusCode(), [403, 404], 'a group member published the posts of the group');
    }

    /**
     * @return array{victim: array{id: string, email: string, token: string}, attacker: array{id: string, email: string, token: string}, tokenId: string, newToken: string}
     */
    private function attackerWithCreateAccessOnVictim(): array
    {
        $victim = $this->registerUser('token-victim');
        $attacker = $this->registerUser('token-attacker');
        $this->grantInGraph('HAS_CREATE_ACCESS', $attacker['id'], $victim['id']);
        $this->grantInGraph('HAS_READ_ACCESS', $attacker['id'], $victim['id']);
        $newToken = $this->createTokenFor($attacker['email']);
        // the token must not be used before the attack: its owner is cached for a while after the first use

        return ['victim' => $victim, 'attacker' => $attacker, 'tokenId' => $this->tokenIdOfRawToken($newToken), 'newToken' => $newToken];
    }

    private function tokenIdOfRawToken(string $rawToken): string
    {
        $row = $this->getCypherClient()->run(
            'MATCH (t:Token {hash: $hash}) RETURN t.id AS id',
            ['hash' => hash('sha3-256', $rawToken)]
        )->first();

        return (string) $row->get('id');
    }

    public function testTokenCanNotBeHandedToAnotherUser(): void
    {
        $setup = $this->attackerWithCreateAccessOnVictim();

        $response = $this->runPostRequest('/', $setup['attacker']['token'], ['type' => 'OWNS', 'start' => $setup['victim']['id'], 'end' => $setup['tokenId']]);

        $this->assertSame(403, $response->getStatusCode(), 'a token was handed to another user');
        $this->assertSame(0, $this->countRelationsInGraph('OWNS', $setup['victim']['id'], $setup['tokenId']));
    }

    public function testMovedTokenDoesNotActAsTheVictim(): void
    {
        $setup = $this->attackerWithCreateAccessOnVictim();

        $this->runPostRequest('/', $setup['attacker']['token'], ['type' => 'OWNS', 'start' => $setup['victim']['id'], 'end' => $setup['tokenId']]);
        $row = $this->getCypherClient()->run(
            'MATCH (:User {id: $user})-[r:OWNS]->(:Token {id: $token}) RETURN r.id AS id',
            ['user' => $setup['attacker']['id'], 'token' => $setup['tokenId']]
        )->first();
        $this->runDeleteRequest('/'.$row->get('id'), $setup['attacker']['token']);

        $response = $this->runGetRequest('/me', $setup['newToken']);
        if (200 === $response->getStatusCode()) {
            $this->assertNotSame($setup['victim']['id'], $this->getBody($response)['id'], 'the token acts as the victim');
        } else {
            $this->assertSame(401, $response->getStatusCode());
        }
    }

    public function testOtherRelationsToTokensAreStillOrdinaryRelations(): void
    {
        $setup = $this->attackerWithCreateAccessOnVictim();

        $response = $this->runPostRequest('/', $setup['attacker']['token'], ['type' => 'REFERENCES', 'start' => $setup['attacker']['id'], 'end' => $setup['tokenId']]);

        $this->assertSame(201, $response->getStatusCode());
    }
}
