<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Adding users to groups and removing them again. Group membership is a grant relation, too: `(user)-[:IS_IN_GROUP]->(group)`.
 */
class GroupMembershipTest extends BaseRequestTestCase
{
    use GoverningScenarioTrait;

    public function testGroupOwnerCanAddANewlyJoinedUserWithReadAccessToTheUserOnly(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['giver']['token'], 'Group', 'group of the giver');
        $shared = $this->createNodeAs($scenario['giver']['token'], 'Data', 'shared data');
        $this->grantInGraph('OWNS', $group, $shared);
        $this->assertSame(404, $this->runGetRequest('/'.$shared, $scenario['recipient']['token'])->getStatusCode(), 'precondition');

        $this->assertSame(201, $this->postAs($scenario['giver']['token'], ['type' => 'IS_IN_GROUP', 'start' => $scenario['recipient']['id'], 'end' => $group]));

        $this->assertSame(200, $this->runGetRequest('/'.$shared, $scenario['recipient']['token'])->getStatusCode());
    }

    public function testMemberOfAGroupCanNotAddOthersToIt(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $this->grantInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'IS_IN_GROUP', 'start' => $scenario['recipient']['id'], 'end' => $group]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->countRelationsInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group));
    }

    public function testMembershipAloneGivesNoGovernAccessToTheGroupNode(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $this->grantInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $group]);

        $this->assertSame(403, $status, 'members have read and create access to the group node, but they can not pass it on');
    }

    public function testMemberOfAGroupWhichGovernsAnElementCanHandOutAccessToIt(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        foreach (['READ', 'UPDATE', 'GOVERN'] as $access) {
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $access), $group, $scenario['document']);
        }
        $this->grantInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['giver']['id'], $scenario['recipient']['id']);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(201, $status, 'govern access is inherited through the group, like every other access to elements');
    }

    public function testMemberCanLeaveTheGroupByDeletingTheirMembership(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $membership = $this->grantInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group);

        $status = $this->runDeleteRequest('/'.$membership, $scenario['giver']['token'])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertSame(0, $this->countRelationsInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group));
    }

    public function testGroupOwnerCanRemoveAMemberFromTheGroup(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $shared = $this->createNodeAs($scenario['owner']['token'], 'Data', 'shared data');
        $this->grantInGraph('OWNS', $group, $shared);
        $membership = $this->grantInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['owner']['id'], $scenario['recipient']['id']);
        $this->assertSame(200, $this->runGetRequest('/'.$shared, $scenario['recipient']['token'])->getStatusCode(), 'precondition');

        $status = $this->runDeleteRequest('/'.$membership, $scenario['owner']['token'])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertSame(404, $this->runGetRequest('/'.$shared, $scenario['recipient']['token'])->getStatusCode());
    }

    public function testGroupOwnerCanNotRemoveAMemberTheyCanNotSee(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $membership = $this->grantInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group);

        $this->assertSame(404, $this->runDeleteRequest('/'.$membership, $scenario['owner']['token'])->getStatusCode());
        $this->assertSame(1, $this->countRelationsInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group));
    }

    public function testMemberCanNotRemoveOtherMembers(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['owner']['token'], 'Group', 'group of the owner');
        $this->grantInGraph('IS_IN_GROUP', $scenario['giver']['id'], $group);
        $membership = $this->grantInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group);

        $this->assertSame(403, $this->runDeleteRequest('/'.$membership, $scenario['giver']['token'])->getStatusCode(), 'the member can see the membership of the other member');
        $this->assertSame(1, $this->countRelationsInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $group));
    }
}
