<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Element;

use App\Factory\Type\RedisKeyFactory;
use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Bulk mode of `POST /` and `POST /<uuid>`, selected by the content type `application/x-ndjson`.
 */
class BulkElementTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    public function testElementsCanBeCreatedChangedAndDeleted(): void
    {
        $user = $this->registerUser('bulk');
        $token = $user['token'];
        $firstId = Uuid::generate()->toString();
        $secondId = Uuid::generate()->toString();

        $results = $this->bulk($token, [
            ['type' => 'Data', 'id' => $firstId, 'data' => ['name' => 'first', 'bulkColor' => 'red']],
            ['method' => 'POST', 'type' => 'Data', 'id' => $secondId],
            ['type' => 'RELATED', 'start' => $firstId, 'end' => $secondId, 'data' => ['bulkWeight' => 1]],
        ]);

        $this->assertSame([201, 201, 201], array_column($results, 'status'));
        $this->assertSame([1, 2, 3], array_column($results, 'line'));
        $this->assertSame('/'.$firstId, $results[0]['location']);
        $relationId = substr($results[2]['location'], 1);
        $this->assertSame(['bulkWeight' => 1], $this->getData($token, $relationId));
        $this->assertHasSingleOwner($token, $firstId, $user['id']);
        $this->assertIsCreatedBy($token, $firstId, $user['id']);

        $results = $this->bulk($token, [
            ['method' => 'PATCH', 'id' => $firstId, 'data' => ['bulkColor' => null, 'bulkSize' => 3]],
            ['method' => 'PUT', 'id' => $secondId, 'data' => ['name' => 'replaced']],
            ['method' => 'PATCH', 'id' => $relationId, 'data' => ['bulkWeight' => 2]],
        ]);

        $this->assertSame([204, 204, 204], array_column($results, 'status'));
        $this->assertEquals(['name' => 'first', 'bulkSize' => 3], $this->getData($token, $firstId));
        $this->assertSame(['name' => 'replaced'], $this->getData($token, $secondId));
        $this->assertSame(['bulkWeight' => 2], $this->getData($token, $relationId));

        $results = $this->bulk($token, [
            ['method' => 'DELETE', 'id' => $firstId],
            ['method' => 'DELETE', 'id' => $secondId],
        ]);

        $this->assertSame([204, 204], array_column($results, 'status'));
        foreach ([$firstId, $secondId, $relationId] as $id) {
            $this->assertSame(404, $this->runRequest('GET', '/'.$id, $token)->getStatusCode());
        }
    }

    public function testBulkStoresTheSameAsSingleRequests(): void
    {
        $user = $this->registerUser('bulk');
        $token = $user['token'];
        $data = [
            'name' => 'same',
            'bulkLong' => str_repeat('a long text which is stored in the document database ', 100),
            'bulkShort' => 'text',
            'bulkNumber' => 1.5,
            'bulkFlag' => false,
            'bulkList' => [1, 2, 3],
            'bulkEmptyList' => [],
            'bulkNested' => ['a' => ['b' => 'c']],
        ];
        $patch = ['name' => null, 'bulkLong' => 'short', 'bulkShort' => str_repeat('grown ', 1000), 'bulkAdded' => true];

        $response = $this->runPostRequest('/', $token, ['type' => 'Data', 'data' => $data]);
        $this->assertIsCreatedResponse($response);
        $singleId = $this->getUuidFromLocation($response);
        $bulkId = substr($this->bulk($token, [['type' => 'Data', 'data' => $data]])[0]['location'], 1);
        $this->assertEquals($this->getData($token, $singleId), $this->getData($token, $bulkId));

        $this->assertNoContentResponse($this->runPatchRequest('/'.$singleId, $token, $patch));
        $this->assertSame(204, $this->bulk($token, [['method' => 'PATCH', 'id' => $bulkId, 'data' => $patch]])[0]['status']);
        $this->assertEquals($this->getData($token, $singleId), $this->getData($token, $bulkId));

        $this->assertNoContentResponse($this->runPutRequest('/'.$singleId, $token, $data));
        $this->assertSame(204, $this->bulk($token, [['method' => 'PUT', 'id' => $bulkId, 'data' => $data]])[0]['status']);
        $this->assertEquals($this->getData($token, $singleId), $this->getData($token, $bulkId));
    }

    public function testFailingLinesDoNotStopTheOtherLines(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $failedId = Uuid::generate()->toString();

        $response = $this->sendBulk($token, implode("\n", [
            '{"type":"Data"}',
            '{"type":',
            '[1,2]',
            '{"method":"GET","id":"'.Uuid::generate()->toString().'"}',
            '{"type":"Data","unknown":1}',
            '{"type":"Token","id":"'.$failedId.'"}',
            '{"type":"RELATED","start":"'.$failedId.'","end":"'.$failedId.'"}',
            '{"method":"PATCH","id":"'.Uuid::generate()->toString().'","data":{}}',
            '{"method":"DELETE","id":"not an id"}',
            '{"type":"Data"}',
        ]));
        $results = $this->getResults($response);

        $this->assertSame([201, 400, 400, 400, 400], array_column(array_slice($results, 0, 5), 'status'));
        $this->assertGreaterThanOrEqual(400, $results[5]['status']);
        $this->assertSame(424, $results[6]['status']);
        $this->assertSame(404, $results[7]['status']);
        $this->assertSame(400, $results[8]['status']);
        $this->assertSame(201, $results[9]['status']);
        $this->assertSame(range(1, 10), array_column($results, 'line'));
        $this->assertSame(424, $results[6]['problem']['status']);
    }

    public function testElementsMayOnlyBeTargetedOnce(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $id = $this->createNodeAs($token);

        $results = $this->bulk($token, [
            ['method' => 'PATCH', 'id' => $id, 'data' => ['name' => 'changed']],
            ['method' => 'DELETE', 'id' => $id],
        ]);

        $this->assertSame([204, 400], array_column($results, 'status'));
        $this->assertSame(['name' => 'changed'], $this->getData($token, $id));
    }

    public function testElementsOfOtherUsersCanNeitherBeSeenNorChanged(): void
    {
        $owner = $this->registerUser('bulk');
        $stranger = $this->registerUser('bulk');
        $nodeId = $this->createNodeAs($owner['token']);
        $otherNodeId = $this->createNodeAs($owner['token']);
        $relationId = substr($this->bulk($owner['token'], [['type' => 'RELATED', 'start' => $nodeId, 'end' => $otherNodeId]])[0]['location'], 1);
        $ownId = $this->createNodeAs($stranger['token']);
        $unknownId = Uuid::generate()->toString();

        foreach (['PATCH', 'PUT', 'DELETE'] as $method) {
            $lines = [];
            foreach ([$nodeId, $relationId, $unknownId] as $id) {
                $lines[] = 'DELETE' === $method ? ['method' => $method, 'id' => $id] : ['method' => $method, 'id' => $id, 'data' => ['name' => 'stolen']];
            }
            $results = $this->bulk($stranger['token'], $lines);
            $this->assertSame([404, 404, 404], array_column($results, 'status'), $method);
            $this->assertSame($results[2]['problem'], $results[0]['problem'], 'Hidden and unknown elements look the same.');
        }

        $results = $this->bulk($stranger['token'], [
            ['type' => 'RELATED', 'start' => $ownId, 'end' => $nodeId],
            ['type' => 'RELATED', 'start' => $ownId, 'end' => $unknownId],
        ]);
        $this->assertNotSame(201, $results[0]['status']);
        $this->assertSame($results[1]['status'], $results[0]['status']);
        $results = $this->bulk($stranger['token'], [['type' => 'Data', 'id' => $nodeId]]);
        $this->assertNotSame(201, $results[0]['status']);
        $this->assertSame(['name' => 'audit node'], $this->getData($owner['token'], $nodeId));

        $this->assertIsProblemResponse($this->sendBulk($stranger['token'], '{"type":"Data"}', '/'.$nodeId), 404);
        $this->assertIsProblemResponse($this->sendBulk($stranger['token'], '{"type":"Data"}', '/'.$unknownId), 404);
    }

    public function testReadAccessDoesNotAllowChanges(): void
    {
        $owner = $this->registerUser('bulk');
        $reader = $this->registerUser('bulk');
        $nodeId = $this->createNodeAs($owner['token']);
        $this->grantInGraph('HAS_READ_ACCESS', $reader['id'], $nodeId);

        $results = $this->bulk($reader['token'], [['method' => 'PATCH', 'id' => $nodeId, 'data' => ['name' => 'changed']]]);
        $this->assertSame(403, $results[0]['status']);
        $results = $this->bulk($reader['token'], [['method' => 'DELETE', 'id' => $nodeId]]);
        $this->assertSame(403, $results[0]['status']);
        $results = $this->getResults($this->sendBulk($reader['token'], '{"type":"Data"}', '/'.$nodeId));
        $this->assertSame(403, $results[0]['status']);
    }

    public function testConditionalAccessIsRespected(): void
    {
        $owner = $this->registerUser('bulk');
        $user = $this->registerUser('bulk');
        $matchingId = $this->createNodeAs($owner['token'], 'Data');
        $otherId = $this->createNodeAs($owner['token'], 'Folder');
        foreach (['HAS_READ_ACCESS', 'HAS_UPDATE_ACCESS'] as $type) {
            $this->grantInGraph($type, $user['id'], $matchingId, ['onLabel' => 'Data']);
            $this->grantInGraph($type, $user['id'], $otherId, ['onLabel' => 'Data']);
        }

        $results = $this->bulk($user['token'], [
            ['method' => 'PATCH', 'id' => $matchingId, 'data' => ['name' => 'changed']],
            ['method' => 'PATCH', 'id' => $otherId, 'data' => ['name' => 'changed']],
        ]);

        $this->assertSame([204, 404], array_column($results, 'status'));
    }

    public function testBulkBelowAnElementIsLimitedToItsChildren(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $parentId = $this->createNodeAs($token, 'Folder');
        $childId = $this->createNodeAs($token, 'Data', 'child', '/'.$parentId);
        $otherId = $this->createNodeAs($token);

        $results = $this->getResults($this->sendBulk($token, $this->toNdjson([
            ['method' => 'PATCH', 'id' => $childId, 'data' => ['name' => 'changed']],
            ['method' => 'PATCH', 'id' => $otherId, 'data' => ['name' => 'changed']],
            ['method' => 'DELETE', 'id' => Uuid::generate()->toString()],
            ['type' => 'RELATED', 'start' => $childId, 'end' => $otherId],
            ['type' => 'Data'],
        ]), '/'.$parentId));

        $this->assertSame([204, 400, 404, 400, 201], array_column($results, 'status'));
        $this->assertHasSingleOwner($token, substr($results[4]['location'], 1), $parentId);
    }

    public function testDeletionCanBeRejectedIfItWouldOrphanElements(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $parentId = $this->createNodeAs($token, 'Folder');
        $childId = $this->createNodeAs($token, 'Data', 'child', '/'.$parentId);

        $results = $this->getResults($this->sendBulk($token, $this->toNdjson([['method' => 'DELETE', 'id' => $parentId]]), '/', ['Prefer' => 'orphans=reject']));
        $this->assertSame(409, $results[0]['status']);

        $response = $this->sendBulk($token, $this->toNdjson([['method' => 'DELETE', 'id' => $parentId], ['method' => 'DELETE', 'id' => $childId]]), '/', ['Prefer' => 'orphans=reject']);
        $this->assertSame('orphans=reject', $response->getHeaderLine('Preference-Applied'));
        $this->assertSame([204, 204], array_column($this->getResults($response), 'status'));
    }

    public function testLockedElementsAreNotChanged(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $folderId = $this->createNodeAs($token, 'Folder');
        $lockedId = $this->createNodeAs($token, 'Folder', 'locked', '/'.$folderId);
        $freeId = $this->createNodeAs($token, 'Data', 'free');
        $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $response = $this->runUploadRequest('LOCK', sprintf('/webdav/%s', $lockedId), $body, $token, ['Content-Type' => 'application/xml; charset=utf-8']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $results = $this->bulk($token, [
            ['method' => 'PATCH', 'id' => $lockedId, 'data' => ['name' => 'changed']],
            ['method' => 'PATCH', 'id' => $freeId, 'data' => ['name' => 'changed']],
        ]);
        $this->assertSame([423, 204], array_column($results, 'status'));
        $results = $this->bulk($token, [['method' => 'DELETE', 'id' => $lockedId]]);
        $this->assertSame(423, $results[0]['status']);
        $this->assertSame(['name' => 'locked'], $this->getData($token, $lockedId));
    }

    public function testElementsWhichAnotherRequestModifiesAreNotTouched(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $heldId = $this->createNodeAs($token);
        $freeId = $this->createNodeAs($token);
        $redis = new RedisClient($_ENV['REDIS_AUTH']);
        $key = (string) (new RedisKeyFactory())->getElementRequestLockRedisKey(Uuid::fromString($heldId));
        $redis->set($key, 'test', 'PX', 60_000);
        try {
            foreach (['PATCH', 'DELETE'] as $method) {
                $lines = array_map(static fn (string $id): array => 'DELETE' === $method ? ['method' => $method, 'id' => $id] : ['method' => $method, 'id' => $id, 'data' => ['name' => 'changed']], [$heldId, $freeId]);
                $this->assertSame([409, 204], array_column($this->bulk($token, $lines), 'status'), $method);
            }
            $this->assertSame('test', $redis->get($key), 'The lock of the other request has to stay.');
        } finally {
            $redis->del([$key]);
        }
        $this->assertSame(['name' => 'audit node'], $this->getData($token, $heldId));
    }

    public function testElementsOfATypeWhoseSchemaIsWrittenAreLocked(): void
    {
        $token = $this->registerUser('bulk')['token'];
        // a type of its own, so that the lock affects no other test
        $type = 'BulkLocked'.bin2hex(random_bytes(6));
        $id = $this->createNodeAs($token, $type);
        $redis = new RedisClient($_ENV['REDIS_AUTH']);
        $key = (string) (new RedisKeyFactory())->getTypeWriteLockRedisKey($type);
        $redis->set($key, 'test', 'PX', 60_000);
        try {
            $results = $this->bulk($token, [['type' => $type], ['type' => 'Data']]);
            $this->assertSame([423, 201], array_column($results, 'status'));
            $this->assertSame(423, $this->bulk($token, [['method' => 'PATCH', 'id' => $id, 'data' => ['name' => 'changed']]])[0]['status']);
            $this->assertSame(423, $this->bulk($token, [['method' => 'DELETE', 'id' => $id]])[0]['status']);
        } finally {
            $redis->del([$key]);
        }
        $this->assertSame(['name' => 'audit node'], $this->getData($token, $id));
    }

    public function testRecursiveLocksAreRespectedLikeByTheSingleEndpoints(): void
    {
        $user = $this->registerUser('bulk');
        $token = $user['token'];
        $lockedFolderId = $this->createNodeAs($token, 'Folder');
        $subFolderId = $this->createNodeAs($token, 'Folder', 'sub', '/'.$lockedFolderId);
        $deepFolderId = $this->createNodeAs($token, 'Folder', 'deep', '/'.$subFolderId);
        $dataId = $this->createNodeAs($token, 'Data', 'data', '/'.$subFolderId);
        $ownsId = $this->getParentRelationId($token, $dataId);
        $aboveId = $this->createNodeAs($token, 'Folder');
        $lockedChildId = $this->createNodeAs($token, 'Folder', 'locked', '/'.$aboveId);
        $freeId = $this->createNodeAs($token, 'Data', 'free');
        foreach ([$lockedFolderId, $lockedChildId] as $id) {
            $body = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
            $response = $this->runUploadRequest('LOCK', sprintf('/webdav/%s', $id), $body, $token, ['Content-Type' => 'application/xml; charset=utf-8', 'Depth' => 'infinity']);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        }

        // creations in a folder below a locked one
        $this->assertSame(423, $this->runPostRequest('/'.$subFolderId, $token, ['type' => 'Data'])->getStatusCode());
        $results = $this->getResults($this->sendBulk($token, $this->toNdjson([['type' => 'Data'], ['type' => 'Data']]), '/'.$subFolderId));
        $this->assertSame([423, 423], array_column($results, 'status'));

        $relation = ['type' => 'OWNS', 'start' => $deepFolderId, 'end' => $freeId];
        $this->assertSame(423, $this->runPostRequest('/', $token, $relation)->getStatusCode());
        $results = $this->bulk($token, [$relation, ['type' => 'RELATED', 'start' => $deepFolderId, 'end' => $freeId]]);
        $this->assertSame([423, 201], array_column($results, 'status'));

        $this->assertSame(423, $this->runPatchRequest('/'.$deepFolderId, $token, ['name' => 'changed'])->getStatusCode());
        $results = $this->bulk($token, [
            ['method' => 'PATCH', 'id' => $deepFolderId, 'data' => ['name' => 'changed']],
            ['method' => 'PATCH', 'id' => $freeId, 'data' => ['name' => 'changed']],
        ]);
        $this->assertSame([423, 204], array_column($results, 'status'));

        // a member of a locked folder, its ownership, and a folder which has something locked below it
        foreach ([$dataId, $ownsId, $aboveId] as $id) {
            $this->assertSame(423, $this->runDeleteRequest('/'.$id, $token)->getStatusCode(), $id);
        }
        $results = $this->bulk($token, array_map(static fn (string $id): array => ['method' => 'DELETE', 'id' => $id], [$dataId, $ownsId, $aboveId, $freeId]));
        $this->assertSame([423, 423, 423, 204], array_column($results, 'status'));
        $this->assertSame('data', $this->getData($token, $dataId)['name']);
    }

    public function testRequestsWhichAreRejectedAsAWhole(): void
    {
        $token = $this->registerUser('bulk')['token'];

        $this->assertIsProblemResponse($this->sendBulk($token, ''), 400);
        $this->assertIsProblemResponse($this->sendBulk($token, '{"type":"Data"}', '/', ['If-Match' => '"etag"']), 400);
        $this->assertIsProblemResponse($this->sendBulk($token, str_repeat("{}\n", 10001)), 400);
        $this->assertSame(401, $this->sendBulk('secret-token:notAToken', '{"type":"Data"}')->getStatusCode());
        $this->assertContains($this->sendBulk(null, '{"type":"Data"}')->getStatusCode(), [401, 403]);
    }

    public function testRepeatingARequestWithTheSameIdempotencyKeyChangesNothing(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $headers = ['Idempotency-Key' => '"'.bin2hex(random_bytes(16)).'"'];

        $first = $this->sendBulk($token, '{"type":"Data"}', '/', $headers);
        $second = $this->sendBulk($token, '{"type":"Data"}', '/', $headers);

        $this->assertSame((string) $first->getBody(), (string) $second->getBody());
        $this->assertSame('true', $second->getHeaderLine('Idempotent-Replayed'));
    }

    public function testManagedElementsAndAccessRelationsFollowTheRulesOfSingleRequests(): void
    {
        $owner = $this->registerUser('bulk');
        $user = $this->registerUser('bulk');
        $nodeId = $this->createNodeAs($owner['token']);
        $this->grantInGraph('HAS_READ_ACCESS', $user['id'], $nodeId);
        $this->grantInGraph('HAS_UPDATE_ACCESS', $user['id'], $nodeId);
        $tokenResponse = $this->runRequest('GET', '/token', $user['token']);
        $this->assertSame(200, $tokenResponse->getStatusCode());
        $tokenId = $this->getBody($tokenResponse)['id'];

        foreach (['HAS_READ_ACCESS', 'HAS_GOVERN_ACCESS', 'HAS_DELETE_ACCESS', 'IS_IN_GROUP', 'OWNS'] as $type) {
            $relation = ['type' => $type, 'start' => $user['id'], 'end' => $nodeId];
            $single = $this->runPostRequest('/', $user['token'], $relation)->getStatusCode();
            $this->assertNotSame(201, $single, $type);
            $this->assertSame($single, $this->bulk($user['token'], [$relation])[0]['status'], $type);
        }

        foreach ([$user['id'], $tokenId, $owner['id']] as $id) {
            $data = ['state' => 'active', 'expirationDate' => null, 'name' => 'changed'];
            $single = $this->runPatchRequest('/'.$id, $user['token'], $data)->getStatusCode();
            $this->assertSame($single, $this->bulk($user['token'], [['method' => 'PATCH', 'id' => $id, 'data' => $data]])[0]['status']);
        }

        foreach (['Token', 'Upload', 'Schema', '_PartialCollection'] as $type) {
            $single = $this->runPostRequest('/', $user['token'], ['type' => $type])->getStatusCode();
            $this->assertNotSame(201, $single, $type);
            $this->assertSame($single, $this->bulk($user['token'], [['type' => $type]])[0]['status'], $type);
        }

        $single = $this->runDeleteRequest('/'.$owner['id'], $user['token'])->getStatusCode();
        $this->assertSame($single, $this->bulk($user['token'], [['method' => 'DELETE', 'id' => $owner['id']]])[0]['status']);
    }

    public function testTheOrderOfLinesDoesNotMatter(): void
    {
        $user = $this->registerUser('bulk');
        $token = $user['token'];

        foreach (['ABR', 'ARB', 'BAR', 'BRA', 'RAB', 'RBA'] as $order) {
            $firstId = Uuid::generate()->toString();
            $secondId = Uuid::generate()->toString();
            $lines = [
                'A' => ['type' => 'Data', 'id' => $firstId],
                'B' => ['type' => 'Data', 'id' => $secondId],
                'R' => ['type' => 'RELATED', 'start' => $firstId, 'end' => $secondId],
            ];

            $results = $this->bulk($token, array_map(static fn (string $key): array => $lines[$key], str_split($order)));

            $this->assertSame([201, 201, 201], array_column($results, 'status'), $order);
            // the results keep the order of the request
            $relationId = substr($results[(int) strpos($order, 'R')]['location'], 1);
            $this->assertSame('/'.$firstId, $results[(int) strpos($order, 'A')]['location'], $order);
            $relation = $this->getBody($this->runRequest('GET', '/'.$relationId, $token));
            $this->assertSame([$firstId, $secondId], [$relation['start'], $relation['end']], $order);

            // the deletion of the relation and of one of its nodes, in both orders
            $deletions = [['method' => 'DELETE', 'id' => $relationId], ['method' => 'DELETE', 'id' => $firstId]];
            $results = $this->bulk($token, str_contains('ABR ARB BAR', $order) ? $deletions : array_reverse($deletions));
            $this->assertSame([204, 204], array_column($results, 'status'), $order);
            $this->assertSame(404, $this->runRequest('GET', '/'.$relationId, $token)->getStatusCode(), $order);
            $this->assertSame(200, $this->runRequest('GET', '/'.$secondId, $token)->getStatusCode(), $order);
        }
    }

    public function testARelationToANodeWhichTheRequestDeletesFailsInAnyOrder(): void
    {
        $token = $this->registerUser('bulk')['token'];

        foreach ([false, true] as $deletionFirst) {
            $deletedId = $this->createNodeAs($token);
            $keptId = $this->createNodeAs($token);
            $lines = [
                ['type' => 'RELATED', 'start' => $keptId, 'end' => $deletedId],
                ['method' => 'DELETE', 'id' => $deletedId],
            ];

            $results = $this->bulk($token, $deletionFirst ? array_reverse($lines) : $lines);

            $this->assertSame($deletionFirst ? [204, 424] : [424, 204], array_column($results, 'status'));
        }
    }

    public function testSendingABatchAgainStillCreatesItsRelations(): void
    {
        $token = $this->registerUser('bulk')['token'];
        [$firstId, $secondId] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $lines = [
            ['type' => 'Data', 'id' => $firstId],
            ['type' => 'Data', 'id' => $firstId],
            ['type' => 'Data', 'id' => $secondId],
            ['type' => 'RELATED', 'start' => $firstId, 'end' => $secondId],
        ];

        $this->assertSame([201, 400, 201, 201], array_column($this->bulk($token, $lines), 'status'));
        $this->assertSame([400, 400, 400, 201], array_column($this->bulk($token, $lines), 'status'));
    }

    public function testChangesExpireTheEtag(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $id = $this->createNodeAs($token);
        $etag = $this->runRequest('GET', '/'.$id, $token)->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);

        $this->assertSame(204, $this->bulk($token, [['method' => 'PATCH', 'id' => $id, 'data' => ['name' => 'changed']]])[0]['status']);

        $this->assertNotSame($etag, $this->runRequest('GET', '/'.$id, $token)->getHeaderLine('ETag'));
    }

    public function testTheLastOwnershipCanNotBeRemovedWithConditionalDeleteAccess(): void
    {
        $owner = $this->registerUser('bulk');
        $user = $this->registerUser('bulk');
        $parentId = $this->createNodeAs($owner['token'], 'Folder');
        $childId = $this->createNodeAs($owner['token'], 'Data', 'child', '/'.$parentId);
        $ownsId = $this->getParentRelationId($owner['token'], $childId);
        foreach ([$parentId, $childId] as $id) {
            $this->grantInGraph('HAS_READ_ACCESS', $user['id'], $id);
        }
        $this->grantInGraph('HAS_DELETE_ACCESS', $user['id'], $parentId, ['onLabel' => 'Folder']);

        $results = $this->bulk($user['token'], [['method' => 'DELETE', 'id' => $parentId]]);
        $this->assertSame(403, $results[0]['status']);
        $results = $this->bulk($user['token'], [['method' => 'DELETE', 'id' => $ownsId]]);
        $this->assertNotSame(204, $results[0]['status']);
        $this->assertSame(200, $this->runRequest('GET', '/'.$ownsId, $owner['token'])->getStatusCode());
    }

    public function testBulkBelowARelationIsRejected(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $nodeId = $this->createNodeAs($token, 'Folder');
        $childId = $this->createNodeAs($token, 'Data', 'child', '/'.$nodeId);

        $this->assertIsProblemResponse($this->sendBulk($token, '{"type":"Data"}', '/'.$this->getParentRelationId($token, $childId)), 400);
    }

    public function testBigLinesAreProcessedInSeveralChunks(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $text = str_repeat('a', 100_000);

        $results = $this->bulk($token, array_fill(0, 100, ['type' => 'Data', 'data' => ['bulkBigText' => $text]]));

        $this->assertSame([201 => 100], array_count_values(array_column($results, 'status')));
        $this->assertSame($text, $this->getData($token, substr($results[99]['location'], 1))['bulkBigText']);
    }

    public function testMoreElementsThanOneChunk(): void
    {
        $token = $this->registerUser('bulk')['token'];
        $ids = array_map(static fn (): string => Uuid::generate()->toString(), range(1, 1100));

        // the first line needs the last node, which belongs to a later chunk
        $results = $this->bulk($token, [
            ['type' => 'RELATED', 'start' => $ids[0], 'end' => $ids[1099]],
            ...array_map(static fn (string $id): array => ['type' => 'Data', 'id' => $id], $ids),
        ]);
        $this->assertSame([201 => 1101], array_count_values(array_column($results, 'status')));

        $results = $this->bulk($token, array_map(static fn (string $id): array => ['method' => 'DELETE', 'id' => $id], $ids));
        $this->assertSame([204 => 1100], array_count_values(array_column($results, 'status')));
    }

    private function getParentRelationId(string $token, string $id): string
    {
        $body = $this->getBody($this->runRequest('GET', '/'.$id.'/parents', $token));
        $owns = array_values(array_filter($body['relations'], static fn (array $relation): bool => 'OWNS' === $relation['type'] && $relation['end'] === $id));
        $this->assertCount(1, $owns);

        return $owns[0]['id'];
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function toNdjson(array $lines): string
    {
        return implode("\n", array_map(
            static fn (array $line): string => \Safe\json_encode(array_map(static fn (mixed $value): mixed => [] === $value ? new stdClass() : $value, $line)),
            $lines
        ));
    }

    /**
     * @param array<string, string> $headers
     */
    private function sendBulk(?string $token, string $body, string $path = '/', array $headers = []): ResponseInterface
    {
        return $this->runUploadRequest('POST', $path, $body, $token, array_merge(['Content-Type' => 'application/x-ndjson'], $headers));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getResults(ResponseInterface $response): array
    {
        $this->assertSame(207, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $body = $this->getBody($response);
        $this->assertSame('_BulkResponse', $body['type']);
        $results = $body['results'];
        $failed = count(array_filter($results, static fn (array $result): bool => isset($result['problem'])));
        $this->assertSame([count($results), count($results) - $failed, $failed], [$body['total'], $body['succeeded'], $body['failed']]);

        return $results;
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return list<array<string, mixed>>
     */
    private function bulk(string $token, array $lines): array
    {
        return $this->getResults($this->sendBulk($token, $this->toNdjson($lines)));
    }

    /**
     * The properties of the element without those which the server manages.
     *
     * @return array<string, mixed>
     */
    private function getData(string $token, string $id): array
    {
        $response = $this->runRequest('GET', '/'.$id, $token);
        $this->assertSame(200, $response->getStatusCode());

        return array_diff_key($this->getBody($response)['data'], array_flip(['createdAt', 'createdBy', 'updatedAt', 'updatedBy']));
    }
}
