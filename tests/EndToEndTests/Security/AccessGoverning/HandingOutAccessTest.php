<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may create access granting relations (`OWNS`, `IS_IN_GROUP`, `HAS_<ACCESS>_ACCESS`).
 *
 * Rule: the giver needs unconditional `GOVERN` access to the target (the element which receives the access) and
 * unconditional access of the kind which is handed out. `OWNS` and `IS_IN_GROUP` hand out everything. For the recipient
 * (the start node) read access is enough, only `OWNS` needs create access, as it places the target inside of it.
 *
 * Every test builds its own users and graph, see {@see GoverningScenarioTrait}.
 */
class HandingOutAccessTest extends BaseRequestTestCase
{
    use GoverningScenarioTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function accessNames(): iterable
    {
        yield from self::everyAccessName();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accessNamesWithoutGovern(): iterable
    {
        yield 'READ' => ['READ'];
        yield from self::accessNamesWithoutReadAndGovern();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accessNamesWithoutReadAndGovern(): iterable
    {
        yield 'CREATE' => ['CREATE'];
        yield 'UPDATE' => ['UPDATE'];
        yield 'DELETE' => ['DELETE'];
        yield 'SEARCH' => ['SEARCH'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function conditions(): iterable
    {
        yield 'onLabel' => ['onLabel'];
        yield 'onParentLabel' => ['onParentLabel'];
        yield 'onState' => ['onState'];
        yield 'onCreatedByUser' => ['onCreatedByUser'];
    }

    private static function conditionValue(string $condition): mixed
    {
        return match ($condition) {
            'onLabel' => 'Data',
            'onParentLabel' => 'Forum',
            'onState' => '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr',
            default => true,
        };
    }

    #[DataProvider('accessNames')]
    public function testOwnerOfTheDocumentCanHandOutEveryAccessToAnotherUser(string $access): void
    {
        $scenario = $this->scenario([]);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['owner']['id'], $scenario['recipient']['id']);

        $status = $this->postAs($scenario['owner']['token'], ['type' => sprintf('HAS_%s_ACCESS', $access), 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(201, $status);
        $this->assertSame(1, $this->countRelationsInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']));
    }

    #[DataProvider('accessNames')]
    public function testHolderOfGovernAccessAndTheHandedOutAccessCanHandItOutToAnotherUser(string $access): void
    {
        $scenario = $this->scenario(array_unique(['READ', 'GOVERN', $access]));

        $status = $this->postAs($scenario['giver']['token'], ['type' => sprintf('HAS_%s_ACCESS', $access), 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(201, $status);
        $this->assertSame(1, $this->countRelationsInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']));
    }

    #[DataProvider('accessNamesWithoutReadAndGovern')]
    public function testHolderOfGovernAccessCanNotHandOutAnAccessTheyDoNotHold(string $access): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);

        $status = $this->postAs($scenario['giver']['token'], ['type' => sprintf('HAS_%s_ACCESS', $access), 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->countRelationsInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']));
    }

    #[DataProvider('accessNamesWithoutGovern')]
    public function testHolderOfTheAccessWithoutGovernAccessCanNotHandItOut(string $access): void
    {
        $scenario = $this->scenario(array_unique(['READ', $access]));

        $status = $this->postAs($scenario['giver']['token'], ['type' => sprintf('HAS_%s_ACCESS', $access), 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->countRelationsInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['recipient']['id'], $scenario['document']));
    }

    public function testHolderOfGovernAccessAndAllOtherAccessesCanHandOutOwnershipToAGroupTheyOwn(): void
    {
        $scenario = $this->scenario(['READ', 'CREATE', 'UPDATE', 'DELETE', 'SEARCH', 'GOVERN', 'EXECUTE']);
        $ownGroup = $this->createNodeAs($scenario['giver']['token'], 'Group', 'group of the giver');

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'OWNS', 'start' => $ownGroup, 'end' => $scenario['document']]);

        $this->assertSame(201, $status);
    }

    public function testHolderOfGovernAccessAndFourOfTheFiveOtherAccessesCanNotHandOutOwnership(): void
    {
        $scenario = $this->scenario(['READ', 'CREATE', 'UPDATE', 'SEARCH', 'GOVERN', 'EXECUTE']);
        $ownGroup = $this->createNodeAs($scenario['giver']['token'], 'Group', 'group of the giver');

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'OWNS', 'start' => $ownGroup, 'end' => $scenario['document']]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->countRelationsInGraph('OWNS', $ownGroup, $scenario['document']));
    }

    public function testHolderOfAllAccessesCanAddAUserToAGroupThroughTheGroup(): void
    {
        $scenario = $this->scenario([]);
        $groupOfTheGiver = $this->createNodeAs($scenario['giver']['token'], 'Group', 'group of the giver');

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'IS_IN_GROUP', 'start' => $scenario['recipient']['id'], 'end' => $groupOfTheGiver]);

        $this->assertSame(201, $status);
        $this->assertSame(1, $this->countRelationsInGraph('IS_IN_GROUP', $scenario['recipient']['id'], $groupOfTheGiver));
    }

    public function testHolderOfAllAccessesCanAddAUserToTheGroupLikeAnOwner(): void
    {
        $scenario = $this->scenario(['READ', 'CREATE', 'UPDATE', 'DELETE', 'SEARCH', 'GOVERN', 'EXECUTE']);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'IS_IN_GROUP', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(201, $status, 'all accesses are equivalent to ownership, the same as through OWNS');
    }

    #[DataProvider('conditions')]
    public function testHolderOfConditionalAccessCanNotHandItOutEvenWithGovernAccess(string $condition): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN', ['UPDATE', [$condition => self::conditionValue($condition)]]]);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(403, $status);
        $this->assertSame(0, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testGovernAccessOnAParentIsInheritedThroughOwnership(): void
    {
        $scenario = $this->scenario([]);
        $folder = $this->createNodeAs($scenario['owner']['token'], 'Data', 'folder');
        $child = $this->createNodeAs($scenario['owner']['token'], 'Data', 'child', '/'.$folder);
        $this->grantInGraph('OWNS', $folder, $child);
        foreach (['READ', 'UPDATE', 'GOVERN'] as $access) {
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['giver']['id'], $folder);
        }

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $child]);

        $this->assertSame(201, $status);
    }

    public function testGovernAccessOnAChildIsNotInheritedByItsParent(): void
    {
        $scenario = $this->scenario([]);
        $folder = $this->createNodeAs($scenario['owner']['token'], 'Data', 'folder');
        $child = $this->createNodeAs($scenario['owner']['token'], 'Data', 'child', '/'.$folder);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['giver']['id'], $folder);
        foreach (['READ', 'UPDATE', 'GOVERN'] as $access) {
            $this->grantInGraph(sprintf('HAS_%s_ACCESS', $access), $scenario['giver']['id'], $child);
        }

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $folder]);

        $this->assertSame(403, $status);
    }

    public function testUserCanHandOutAccessToTheirOwnUserNode(): void
    {
        $scenario = $this->scenario([]);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['giver']['id']);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['giver']['id']]);

        $this->assertSame(201, $status, 'users own their user node, which is how a directory group can be filled');
    }

    public function testGiverWhoCanNotSeeTheDocumentIsAnsweredWithNotFound(): void
    {
        $scenario = $this->scenario([]);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(404, $status);
    }

    public function testGivingToARecipientTheGiverCanNotSeeIsAnsweredWithNotFound(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN'], false);

        $status = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(404, $status);
        $this->assertSame(0, $this->countRelationsInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $scenario['document']));
    }

    public function testReadAccessToTheRecipientIsEnoughToHandOutAccess(): void
    {
        $scenario = $this->scenario(['READ', 'GOVERN']);

        $createInsideRecipient = $this->postAs($scenario['giver']['token'], ['type' => 'REFERENCES', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);
        $handOutAccess = $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(403, $createInsideRecipient, 'precondition: the giver may not create anything inside the recipient');
        $this->assertSame(201, $handOutAccess);
    }

    public function testOwnershipNeedsCreateAccessToTheRecipient(): void
    {
        $scenario = $this->scenario([]);
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['owner']['id'], $scenario['recipient']['id']);

        $withReadAccessOnly = $this->postAs($scenario['owner']['token'], ['type' => 'OWNS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);
        $this->grantInGraph('HAS_CREATE_ACCESS', $scenario['owner']['id'], $scenario['recipient']['id']);
        $withCreateAccess = $this->postAs($scenario['owner']['token'], ['type' => 'OWNS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]);

        $this->assertSame(403, $withReadAccessOnly);
        $this->assertSame(201, $withCreateAccess);
    }

    public function testHandedOutAccessTakesEffectForTheRecipient(): void
    {
        $scenario = $this->scenario(['READ', 'UPDATE', 'GOVERN']);
        $this->assertSame(404, $this->runGetRequest('/'.$scenario['document'], $scenario['recipient']['token'])->getStatusCode(), 'precondition');

        $this->assertSame(201, $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]));

        $this->assertSame(200, $this->runGetRequest('/'.$scenario['document'], $scenario['recipient']['token'])->getStatusCode());
        $this->assertContains($this->runPatchRequest('/'.$scenario['document'], $scenario['recipient']['token'], ['name' => 'x'])->getStatusCode(), [403, 404], 'read access does not allow updates');
    }

    public function testHandedOutGovernAccessAllowsTheRecipientToHandOutAccessThemselves(): void
    {
        $scenario = $this->scenario(['READ', 'UPDATE', 'GOVERN']);
        $third = $this->registerUser('govern-third');
        $this->grantInGraph('HAS_READ_ACCESS', $scenario['recipient']['id'], $third['id']);
        $this->assertSame(201, $this->postAs($scenario['giver']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]));
        $this->assertSame(201, $this->postAs($scenario['giver']['token'], ['type' => 'HAS_GOVERN_ACCESS', 'start' => $scenario['recipient']['id'], 'end' => $scenario['document']]));

        $status = $this->postAs($scenario['recipient']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $third['id'], 'end' => $scenario['document']]);

        $this->assertSame(201, $status);
    }
}
