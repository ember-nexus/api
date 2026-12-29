<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use PHPUnit\Framework\Attributes\Group;

/**
 * `DELETE /<uuid>` deletes the element itself, everything which loses its owner through that is deleted by
 * `cron:delete-descendants`.
 */
#[Group('test')]
#[Group('command')]
class DeleteElementDescendantsTest extends BaseCronTestCase
{
    // both users see each other
    private const string ALICE_TOKEN = 'secret-token:0FRdQiGVBRB3eoUl42crKA';
    private const string BOB_TOKEN = 'secret-token:Qlp6che6ZV3Rc8Hwf0D5UQ';
    private const string BOB = '02IiNr0GPCxzIMZp7tYjID6M9yLi1iW3FMBLw';

    public function testChainIsDeleted(): void
    {
        $first = $this->createOwnedNode('Data');
        $second = $this->createOwnedNode('Data', $first);
        $third = $this->createOwnedNode('Data', $second);
        $fourth = $this->createOwnedNode('Data', $third);

        $this->deleteNode($first);
        $this->runDeletion();

        $this->assertNodes(0, $first, $second, $third, $fourth);
    }

    public function testDeletingInTheMiddleOfAChainKeepsTheElementsAbove(): void
    {
        $first = $this->createOwnedNode('Data');
        $second = $this->createOwnedNode('Data', $first);
        $third = $this->createOwnedNode('Data', $second);
        $fourth = $this->createOwnedNode('Data', $third);

        $this->deleteNode($third);
        $this->runDeletion();

        $this->assertNodes(1, $first, $second);
        $this->assertNodes(0, $third, $fourth);
    }

    public function testBranchingTreeIsDeletedWithFilesAndRelations(): void
    {
        $root = $this->createOwnedNode('Data');
        $left = $this->createOwnedNode('Data', $root);
        $right = $this->createOwnedNode('Data', $root);
        $leaf = $this->createOwnedNode('Data', $right);
        $sharedByBranches = $this->createOwnedNode('Data', $left);
        $this->createLink('OWNS', $right, $sharedByBranches);
        $this->assertIsCreatedResponse($this->runUploadRequest('POST', sprintf('/%s/file', $leaf), 'content', self::TOKEN, [
            'Upload-Complete' => '?1',
            'Content-Type' => 'application/octet-stream',
        ]), false);
        $this->assertFileExistsInStorage($leaf);
        $outside = $this->createOwnedNode('Data');
        $relation = $this->createLink('RELATED', $outside, $leaf);

        $this->deleteNode($root);
        $this->runDeletion();

        $this->assertNodes(0, $root, $left, $right, $leaf, $sharedByBranches);
        $this->assertNodes(1, $outside);
        $this->assertFileDoesNotExistInStorage($leaf);
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s', $relation), self::TOKEN)->getStatusCode());
    }

    public function testBulkDeletionDeletesDescendantsAndFiles(): void
    {
        $root = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $root);
        $leaf = $this->createOwnedNode('Data', $child);
        $other = $this->createOwnedNode('Data');
        foreach ([$leaf, $other] as $id) {
            $this->assertIsCreatedResponse($this->runUploadRequest('POST', sprintf('/%s/file', $id), 'content', self::TOKEN, [
                'Upload-Complete' => '?1',
                'Content-Type' => 'application/octet-stream',
            ]), false);
            $this->assertFileExistsInStorage($id);
        }

        $response = $this->runUploadRequest('POST', '/', sprintf('{"method":"DELETE","id":"%s"}', $root)."\n".sprintf('{"method":"DELETE","id":"%s"}', $other), self::TOKEN, ['Content-Type' => 'application/x-ndjson']);
        $this->assertSame([204, 204], array_column($this->getBody($response)['results'], 'status'));
        $this->assertFileDoesNotExistInStorage($other);
        $this->runDeletion();

        $this->assertNodes(0, $root, $child, $leaf, $other);
        $this->assertFileDoesNotExistInStorage($leaf);
    }

    public function testElementsWhichAreStillOwnedStayWithTheirContent(): void
    {
        $deleted = $this->createOwnedNode('Data');
        $other = $this->createOwnedNode('Data');
        $group = $this->createOwnedNode('Group');
        $child = $this->createOwnedNode('Data', $deleted);
        $ownedByOther = $this->createOwnedNode('Data', $child);
        $belowOwnedByOther = $this->createOwnedNode('Data', $ownedByOther);
        $ownedByGroup = $this->createOwnedNode('Data', $child);
        $this->createLink('OWNS', $other, $ownedByOther);
        $this->createLink('OWNS', $group, $ownedByGroup);

        $this->deleteNode($deleted);
        $this->runDeletion();

        $this->assertNodes(0, $deleted, $child);
        $this->assertNodes(1, $other, $group, $ownedByOther, $belowOwnedByOther, $ownedByGroup);
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s', $belowOwnedByOther), self::TOKEN)->getStatusCode());
    }

    public function testAccessWithoutOwnershipDoesNotKeepAnElement(): void
    {
        $parent = $this->createOwnedNode('Data', token: self::ALICE_TOKEN);
        $child = $this->createOwnedNode('Data', $parent, self::ALICE_TOKEN);
        $this->createLink('HAS_READ_ACCESS', self::BOB, $child, token: self::ALICE_TOKEN);

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $parent), self::ALICE_TOKEN));
        $this->runDeletion();

        $this->assertNodes(0, $parent, $child);
    }

    public function testCycleWithoutOwnerIsDeleted(): void
    {
        $first = $this->createOwnedNode('Data');
        $second = $this->createOwnedNode('Data', $first);
        $third = $this->createOwnedNode('Data', $second);
        $this->createLink('OWNS', $third, $second);

        $this->deleteNode($first);
        $this->runDeletion();

        $this->assertNodes(0, $first, $second, $third);
    }

    public function testContentOfDeletedGroupIsDeleted(): void
    {
        $group = $this->createOwnedNode('Group');
        $child = $this->createOwnedNode('Data', $group);

        $this->deleteNode($group);
        $this->runDeletion();

        $this->assertNodes(0, $group, $child);
    }

    public function testDeletingTheLastOwnershipDeletesTheElementWithItsContent(): void
    {
        $parent = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $parent);
        $grandchild = $this->createOwnedNode('Data', $child);

        $this->deleteNode($this->getOwnershipId($parent, $child));
        $this->runDeletion();

        $this->assertNodes(1, $parent);
        $this->assertNodes(0, $child, $grandchild);
    }

    public function testOwnershipCanBeTransferred(): void
    {
        $oldOwner = $this->createOwnedNode('Data');
        $newOwner = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $oldOwner);
        $grandchild = $this->createOwnedNode('Data', $child);
        $this->createLink('OWNS', $newOwner, $child);

        $this->deleteNode($this->getOwnershipId($oldOwner, $child));
        $this->runDeletion();

        $this->assertNodes(1, $oldOwner, $newOwner, $child, $grandchild);
    }

    public function testRemovingTheLastOwnershipNeedsDeleteAccess(): void
    {
        $parent = $this->createOwnedNode('Data', token: self::ALICE_TOKEN);
        $child = $this->createOwnedNode('Data', $parent, self::ALICE_TOKEN);
        $other = $this->createOwnedNode('Data', token: self::ALICE_TOKEN);
        $secondOwnership = $this->createLink('OWNS', $other, $child, token: self::ALICE_TOKEN);
        $this->createLink('HAS_READ_ACCESS', self::BOB, $parent, token: self::ALICE_TOKEN);
        $this->createLink('HAS_GOVERN_ACCESS', self::BOB, $child, token: self::ALICE_TOKEN);
        $this->createLink('HAS_READ_ACCESS', self::BOB, $other, token: self::ALICE_TOKEN);
        $ownership = $this->getOwnershipId($parent, $child);

        // an ownership which is not the last one can be revoked
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $secondOwnership), self::BOB_TOKEN));
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $ownership), self::BOB_TOKEN), 403);
        $this->runDeletion();

        $this->assertNodes(1, $parent, $child, $other);
    }

    public function testOrphansCanBeRejected(): void
    {
        $parent = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $parent);

        foreach ([$parent, $this->getOwnershipId($parent, $child)] as $id) {
            $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $id), self::TOKEN, ['Prefer' => 'orphans=reject']), 409);
        }
        $this->runDeletion();

        $this->assertNodes(1, $parent, $child);
    }

    public function testRejectingOrphansAllowsDeletionsWhichLeaveNone(): void
    {
        $parent = $this->createOwnedNode('Data');
        $other = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $parent);
        $grandchild = $this->createOwnedNode('Data', $child);
        $this->createLink('OWNS', $other, $child);

        foreach ([$this->getOwnershipId($parent, $child), $parent] as $id) {
            $response = $this->runDeleteRequest(sprintf('/%s', $id), self::TOKEN, ['Prefer' => 'orphans=reject']);
            $this->assertIsDeletedResponse($response);
            $this->assertSame('orphans=reject', $response->getHeaderLine('Preference-Applied'));
        }
        $this->runDeletion();

        $this->assertNodes(1, $other, $child, $grandchild);
    }

    public function testDeletingARelationKeepsTheElements(): void
    {
        $parent = $this->createOwnedNode('Data');
        $child = $this->createOwnedNode('Data', $parent);
        $relation = $this->createLink('RELATED', $parent, $child);

        $this->deleteNode($relation);
        $this->runDeletion();

        $this->assertNodes(1, $parent, $child);
    }

    public function testConditionalDeleteAccessIsNotEnoughForElementsWithChildren(): void
    {
        $parent = $this->createOwnedNode('Data', token: self::ALICE_TOKEN);
        $child = $this->createOwnedNode('Data', $parent, self::ALICE_TOKEN);
        $this->createLink('HAS_READ_ACCESS', self::BOB, $parent, token: self::ALICE_TOKEN);
        $this->createLink('HAS_DELETE_ACCESS', self::BOB, $parent, ['onLabel' => 'Data'], self::ALICE_TOKEN);

        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $parent), self::BOB_TOKEN), 403);
        $this->runDeletion();

        $this->assertNodes(1, $parent, $child);
    }

    private function createOwnedNode(string $type, ?string $parentId = null, string $token = self::TOKEN): string
    {
        $response = $this->runPostRequest(null === $parentId ? '/' : sprintf('/%s', $parentId), $token, [
            'type' => $type,
            'data' => ['name' => sprintf('delete descendants %s', $type)],
        ]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createLink(string $type, string $startId, string $endId, array $data = [], string $token = self::TOKEN): string
    {
        $response = $this->runPostRequest('/', $token, ['type' => $type, 'start' => $startId, 'end' => $endId, 'data' => $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function getOwnershipId(string $startId, string $endId): string
    {
        $result = $this->getCypherClient()->run('MATCH ({id: $start})-[r:OWNS]->({id: $end}) RETURN r.id AS id', ['start' => $startId, 'end' => $endId]);

        return $result->first()->get('id');
    }

    private function assertNodes(int $count, string ...$ids): void
    {
        foreach ($ids as $id) {
            $result = $this->getCypherClient()->run('MATCH (n {id: $id}) RETURN count(n) AS count', ['id' => $id]);
            $this->assertSame($count, $result->first()->get('count'), $id);
        }
    }

    private function runDeletion(): void
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:delete-descendants --drain');
        $this->assertSame(0, $exitCode, $output);
    }
}
