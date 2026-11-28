<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AuditFindings;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Audit finding "users can remove or launder the conditions of their own grants". A `HAS_<ACCESS>_ACCESS` relation
 * can carry the conditions `onLabel`, `onParentLabel`, `onState` and `onCreatedByUser`. Whoever holds such a conditional
 * grant must neither be able to.
 *
 * - edit the grant and drop its conditions (changing a relation only needs UPDATE on its start node, which every user
 *   has on their own user node), nor
 * - create a second, unconditional grant on an element they only reach through the conditional one. The grant would
 *   also cover everything the element owns, i.e. elements which the condition was meant to exclude.
 *
 * All test users are registered on the fly, the grants are written straight into the graph as preconditions.
 */
class AccessGrantTamperingTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function conditions(): iterable
    {
        yield 'onCreatedByUser' => ['onCreatedByUser', true];
        yield 'onLabel' => ['onLabel', 'Data'];
        yield 'onParentLabel' => ['onParentLabel', 'Forum'];
        yield 'onState' => ['onState', '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr'];
    }

    /**
     * @return array{owner: array{id: string, email: string, token: string}, user: array{id: string, email: string, token: string}, forum: string, relation: string}
     */
    private function conditionalGrant(string $condition, mixed $value): array
    {
        $owner = $this->registerUser('grant-owner');
        $user = $this->registerUser('grant-user');
        $forum = $this->createNodeAs($owner['token'], 'Forum', 'forum');
        $this->grantInGraph('HAS_READ_ACCESS', $user['id'], $forum);
        $relation = $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $forum, [$condition => $value]);

        return ['owner' => $owner, 'user' => $user, 'forum' => $forum, 'relation' => $relation];
    }

    #[DataProvider('conditions')]
    public function testPutCanNotDropTheConditionsOfAGrant(string $condition, mixed $value): void
    {
        $grant = $this->conditionalGrant($condition, $value);

        $response = $this->runPutRequest('/'.$grant['relation'], $grant['user']['token'], []);

        $this->assertContains($response->getStatusCode(), [403, 404], 'PUT on the own conditional grant was accepted');
        $this->assertSame($value, $this->storedRelationProperties($grant['relation'])[$condition] ?? null, 'the condition was removed');
    }

    #[DataProvider('conditions')]
    public function testPatchCanNotDropTheConditionsOfAGrant(string $condition, mixed $value): void
    {
        $grant = $this->conditionalGrant($condition, $value);

        $response = $this->runPatchRequest('/'.$grant['relation'], $grant['user']['token'], [$condition => null]);

        $this->assertContains($response->getStatusCode(), [400, 403, 404], 'PATCH on the own conditional grant was accepted');
        $this->assertSame($value, $this->storedRelationProperties($grant['relation'])[$condition] ?? null, 'the condition was removed');
    }

    public function testOwnerOfTheTargetCanStillEditAGrantOfAGroup(): void
    {
        $owner = $this->registerUser('grant-owner');
        $forum = $this->createNodeAs($owner['token'], 'Forum', 'forum');
        $group = $this->createNodeAs($owner['token'], 'Group', 'group');
        $relation = $this->grantInGraph('HAS_UPDATE_ACCESS', $group, $forum, ['onCreatedByUser' => true]);

        $response = $this->runPutRequest('/'.$relation, $owner['token'], []);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertArrayNotHasKey('onCreatedByUser', $this->storedRelationProperties($relation));
    }

    /**
     * The user may update the post they wrote (`onCreatedByUser`) but not the replies of others below it. Handing
     * themselves an unconditional grant on the post would change that.
     */
    public function testUnconditionalGrantOnAPostReachedThroughAConditionalGrantIsRefused(): void
    {
        $owner = $this->registerUser('launder-owner');
        $user = $this->registerUser('launder-user');
        $forum = $this->createNodeAs($owner['token'], 'Forum', 'forum');
        $this->grantInGraph('HAS_READ_ACCESS', $user['id'], $forum);
        $this->grantInGraph('HAS_CREATE_ACCESS', $user['id'], $forum);
        $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $forum, ['onCreatedByUser' => true]);
        $post = $this->createNodeAs($user['token'], 'Data', 'post of the user', '/'.$forum);
        $reply = $this->createNodeAs($owner['token'], 'Data', 'reply of somebody else', '/'.$post);
        $this->assertSame(204, $this->runPatchRequest('/'.$post, $user['token'], ['name' => 'edited'])->getStatusCode(), 'precondition: the user may update their post');
        $this->assertContains($this->runPatchRequest('/'.$reply, $user['token'], ['name' => 'edited'])->getStatusCode(), [403, 404], 'precondition: the user may not update the reply of somebody else');

        $response = $this->runPostRequest('/', $user['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $user['id'], 'end' => $post]);

        $this->assertSame(403, $response->getStatusCode(), 'an unconditional grant was created from a conditional one');
        $this->assertSame(0, $this->countRelationsInGraph('HAS_UPDATE_ACCESS', $user['id'], $post));
        $this->assertContains($this->runPatchRequest('/'.$reply, $user['token'], ['name' => 'edited'])->getStatusCode(), [403, 404], 'the user gained access to the reply of somebody else');
    }

    public function testUnconditionalGrantOnAnElementReachedThroughALabelConditionIsRefused(): void
    {
        $owner = $this->registerUser('launder-owner');
        $user = $this->registerUser('launder-user');
        $forum = $this->createNodeAs($owner['token'], 'Forum', 'forum');
        $post = $this->createNodeAs($owner['token'], 'Data', 'post', '/'.$forum);
        $this->grantInGraph('HAS_READ_ACCESS', $user['id'], $forum);
        $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $forum, ['onLabel' => 'Forum']);
        $this->assertSame(204, $this->runPatchRequest('/'.$forum, $user['token'], ['name' => 'edited'])->getStatusCode(), 'precondition: the user may update the forum itself');
        $this->assertContains($this->runPatchRequest('/'.$post, $user['token'], ['name' => 'edited'])->getStatusCode(), [403, 404], 'precondition: the user may not update the posts');

        $response = $this->runPostRequest('/', $user['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $user['id'], 'end' => $forum]);

        $this->assertSame(403, $response->getStatusCode(), 'an unconditional grant was created from a conditional one');
        $this->assertContains($this->runPatchRequest('/'.$post, $user['token'], ['name' => 'edited'])->getStatusCode(), [403, 404], 'the user gained access to the posts');
    }

    public function testOwnerCanStillCreateUnconditionalGrantsForAGroup(): void
    {
        $owner = $this->registerUser('launder-owner');
        $forum = $this->createNodeAs($owner['token'], 'Forum', 'forum');
        $group = $this->createNodeAs($owner['token'], 'Group', 'group');

        $response = $this->runPostRequest('/', $owner['token'], ['type' => 'HAS_UPDATE_ACCESS', 'start' => $group, 'end' => $forum]);

        $this->assertSame(201, $response->getStatusCode());
    }
}
