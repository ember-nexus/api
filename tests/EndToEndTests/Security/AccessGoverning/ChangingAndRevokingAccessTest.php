<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Who may edit and delete access granting relations.
 *
 * - Editing: needs `GOVERN` access to the target and the granted access (both unconditional), as removing a condition
 *   widens the grant. The recipient can not edit their own grant by default.
 * - Deleting: the owner of the start node may delete as before (which is how users leave groups or give up access),
 *   and everybody who has `GOVERN` access to the target, as long as they can see the relation, i.e. both of its nodes.
 *   Relations whose nodes the user can not both read do not exist for the user.
 */
class ChangingAndRevokingAccessTest extends BaseRequestTestCase
{
    use GoverningScenarioTrait;

    public function testHolderOfGovernAccessCanEditTheConditionsOfAGrant(): void
    {
        $scenario = $this->scenario(['READ', 'UPDATE', 'GOVERN']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document'], ['onLabel' => 'Data']);

        $status = $this->runPatchRequest('/'.$grant, $scenario['giver']['token'], ['onLabel' => 'Forum'])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertSame('Forum', $this->storedRelationProperties($grant)['onLabel']);
    }

    public function testHolderOfGovernAccessCanReplaceAGrantWithPut(): void
    {
        $scenario = $this->scenario(['READ', 'UPDATE', 'GOVERN']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document'], ['onLabel' => 'Data']);

        $status = $this->runPutRequest('/'.$grant, $scenario['giver']['token'], [])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertArrayNotHasKey('onLabel', $this->storedRelationProperties($grant));
    }

    public function testRecipientCanNotEditTheirOwnGrantEvenIfItIsUnconditional(): void
    {
        $scenario = $this->scenario([]);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runPatchRequest('/'.$grant, $scenario['recipient']['token'], ['onLabel' => 'Data'])->getStatusCode();

        $this->assertSame(403, $status);
        $this->assertArrayNotHasKey('onLabel', $this->storedRelationProperties($grant));
    }

    public function testRecipientWhoHoldsGovernAccessCanEditTheirGrant(): void
    {
        $scenario = $this->scenario([]);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $this->grantInGraph('HAS_GOVERN_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runPatchRequest('/'.$grant, $scenario['recipient']['token'], ['onLabel' => 'Data'])->getStatusCode();

        $this->assertSame(204, $status);
    }

    public function testOwnerOfTheRecipientGroupWithoutGovernAccessCanNotEditTheGrant(): void
    {
        $scenario = $this->scenario([]);
        $group = $this->createNodeAs($scenario['giver']['token'], 'Group', 'group of the giver');
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['giver']['id'], $scenario['document']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $group, $scenario['document'], ['onLabel' => 'Data']);

        $status = $this->runPutRequest('/'.$grant, $scenario['giver']['token'], [])->getStatusCode();

        $this->assertSame(403, $status);
        $this->assertSame('Data', $this->storedRelationProperties($grant)['onLabel']);
    }

    public function testHolderOfGovernAccessWithoutTheGrantedAccessCanNotEditTheGrant(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document'], ['onLabel' => 'Data']);

        $status = $this->runPutRequest('/'.$grant, $scenario['giver']['token'], [])->getStatusCode();

        $this->assertSame(403, $status);
        $this->assertSame('Data', $this->storedRelationProperties($grant)['onLabel']);
    }

    public function testEditingAGrantWhoseRecipientIsInvisibleIsAnsweredWithNotFound(): void
    {
        $scenario = $this->scenario(['READ', 'UPDATE', 'GOVERN'], false);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document'], ['onLabel' => 'Data']);

        $status = $this->runPutRequest('/'.$grant, $scenario['giver']['token'], [])->getStatusCode();

        $this->assertSame(404, $status);
        $this->assertSame('Data', $this->storedRelationProperties($grant)['onLabel']);
    }

    public function testHolderOfGovernAccessCanRevokeAGrantOfAnotherUser(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runDeleteRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertSame(0, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testRevokedAccessNoLongerWorksForTheRecipient(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $this->assertSame(204, $this->runPatchRequest('/'.$scenario['document'], $scenario['recipient']['token'], ['name' => 'edited'])->getStatusCode(), 'precondition');

        $this->assertSame(204, $this->runDeleteRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode());

        $this->assertContains($this->runPatchRequest('/'.$scenario['document'], $scenario['recipient']['token'], ['name' => 'edited again'])->getStatusCode(), [403, 404]);
    }

    public function testRecipientCanDeleteTheirOwnGrant(): void
    {
        $scenario = $this->scenario([]);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['document']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runDeleteRequest('/'.$grant, $scenario['recipient']['token'])->getStatusCode();

        $this->assertSame(204, $status);
        $this->assertSame(0, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    /**
     * "Moving" a grant: the recipient creates a parallel relation from a node they control, then deletes the original.
     * They can only create the parallel one if they hold `GOVERN` access themselves.
     */
    public function testRecipientWithGovernAccessCanMoveAGrantToTheirOwnGroup(): void
    {
        $scenario = $this->scenario([]);
        foreach (['READ', 'GOVERN'] as $access) {
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']);
        }
        $original = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document'], ['name' => 'original']);
        $group = $this->createNodeAs($scenario['recipient']['token'], 'Group', 'group of the recipient');

        $this->assertSame(201, $this->postAs($scenario['recipient']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $group, 'end' => $scenario['document']]));
        $this->assertSame(204, $this->runDeleteRequest('/'.$original, $scenario['recipient']['token'])->getStatusCode());

        $this->assertSame(0, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
        $this->assertSame(1, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $group, $scenario['document']));
    }

    public function testRecipientWithoutGovernAccessCanNotMoveAGrantToTheirOwnGroup(): void
    {
        $scenario = $this->scenario([]);
        foreach (['READ', 'UPDATE'] as $access) {
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']);
        }
        $group = $this->createNodeAs($scenario['recipient']['token'], 'Group', 'group of the recipient');

        $status = $this->postAs($scenario['recipient']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $group, 'end' => $scenario['document']]);

        $this->assertSame(403, $status);
    }

    public function testUserWhoCanOnlyReadTheTargetCanNotRevokeTheGrantOfAnotherUser(): void
    {
        $scenario = $this->scenario(['READ']);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runDeleteRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode();

        $this->assertSame(403, $status, 'the user can see the grant, it exists for them');
        $this->assertSame(1, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testHolderOfGovernAccessCanNotRevokeAGrantTheyCanNotFullySee(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN'], false);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runDeleteRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode();

        $this->assertSame(404, $status);
        $this->assertSame(404, $this->runGetRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode());
        $this->assertSame(1, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testRelationsWithoutAccessToEitherEndDoNotExistForTheUser(): void
    {
        $scenario = $this->scenario([], false);
        $grant = $this->grantInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']);

        $this->assertSame(404, $this->runGetRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode());
        $this->assertSame(404, $this->runDeleteRequest('/'.$grant, $scenario['giver']['token'])->getStatusCode());
        $this->assertSame(404, $this->runPatchRequest('/'.$grant, $scenario['giver']['token'], ['name' => 'x'])->getStatusCode());
    }

    public function testPointerRelationsStillBelongToTheirStartNode(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);
        $pointer = $this->grantInGraph('REFERENCES', $scenario['recipient']['id'], $scenario['document']);

        $status = $this->runDeleteRequest('/'.$pointer, $scenario['giver']['token'])->getStatusCode();

        $this->assertSame(403, $status, 'governing the end node does not allow to delete pointer relations of others');
        $this->assertSame(1, $this->countRelationsInGraph('REFERENCES', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testExternalUserWithReadAccessCanAttachANoteWhichTheOwnerCanNotRemove(): void
    {
        $scenario = $this->scenario([]);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['giver']['id'], $scenario['document']);
        $note = $this->createNodeAs($scenario['giver']['token'], 'Data', 'note of the external user');

        $this->assertSame(201, $this->postAs($scenario['giver']['token'], ['type' => 'REFERENCES', 'start' => $note, 'end' => $scenario['document']]));

        $this->assertSame(404, $this->runGetRequest('/'.$note, $scenario['owner']['token'])->getStatusCode(), 'the owner does not see the note');
    }
}
