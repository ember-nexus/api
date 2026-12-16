<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use App\Type\Uuid;
use DateTimeImmutable;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\Attributes\Group;

/**
 * Executes `cron:update-ownership`, which recalculates `_groupsWithSearchAccess`/`_usersWithSearchAccess` for
 * elements affected by `OWNS`/`HAS_SEARCH_ACCESS`/`IS_IN_GROUP` relation changes.
 */
#[Group('command')]
class CronUpdateOwnershipTest extends BaseCronTestCase
{
    private const string QUEUE = 'ELASTICSEARCH_UPDATE_OWNERSHIP';
    private const string DEAD_LETTER_QUEUE = 'ELASTICSEARCH_UPDATE_OWNERSHIP.dead-letter';
    private const int QUEUE_MAX_LENGTH = 100_000;

    private function declareQueues(): void
    {
        $connection = $this->getRabbitMqConnection();
        $channel = $connection->channel();
        // matches the durable, bounded, dead-lettered queue configuration used in production
        $channel->queue_declare(self::DEAD_LETTER_QUEUE, false, true, false, false, false, new AMQPTable([
            'x-max-length' => self::QUEUE_MAX_LENGTH,
        ]));
        $channel->queue_declare(self::QUEUE, false, true, false, false, false, new AMQPTable([
            'x-max-length' => self::QUEUE_MAX_LENGTH,
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => self::DEAD_LETTER_QUEUE,
        ]));
        $channel->close();
        $connection->close();
    }

    private function getQueueMessageCount(): int
    {
        $this->declareQueues();

        $connection = $this->getRabbitMqConnection();
        $channel = $connection->channel();
        [, $messageCount] = $channel->queue_declare(self::QUEUE, true);
        $channel->close();
        $connection->close();

        return (int) $messageCount;
    }

    private function publishRawMessage(string $body): void
    {
        $this->declareQueues();

        $connection = $this->getRabbitMqConnection();
        $channel = $connection->channel();
        $channel->basic_publish(new AMQPMessage($body), '', self::QUEUE);
        $channel->close();
        $connection->close();
    }

    /**
     * Non-destructively checks whether a message with this exact body is in the queue (fetched messages are
     * nack'd with requeue). Checked by content rather than total queue depth, since a relation change under test
     * can legitimately leave an extra, unrelated recalculation queued alongside it.
     */
    private function queueContainsMessageWithBody(string $body): bool
    {
        $this->declareQueues();

        $connection = $this->getRabbitMqConnection();
        $channel = $connection->channel();
        $found = false;
        $fetchedMessages = [];
        while (null !== ($message = $channel->basic_get(self::QUEUE))) {
            $fetchedMessages[] = $message;
            if ($message->getBody() === $body) {
                $found = true;
            }
        }
        foreach ($fetchedMessages as $message) {
            $message->nack(true);
        }
        $channel->close();
        $connection->close();

        return $found;
    }

    private function drainQueue(): void
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);
        // messages which fail are requeued, so poison messages of other tests are removed by their third try
        for ($try = 0; $try < 3 && $this->getQueueMessageCount() > 0; ++$try) {
            $this->runConsoleCommand('cron:update-ownership');
        }
        $this->assertSame(0, $this->getQueueMessageCount());
    }

    /**
     * Registers a fresh user and returns [userId, token], independent of any shared/reference fixtures.
     *
     * @return array{0: string, 1: string}
     */
    private function registerUserWithToken(string $identifierPrefix): array
    {
        $email = sprintf('%s-%s@cron-update-ownership.localhost.dev', $identifierPrefix, bin2hex(random_bytes(6)));
        $password = '1234';

        $registerResponse = $this->runPostRequest('/register', null, [
            'type' => 'User',
            'password' => $password,
            'uniqueUserIdentifier' => $email,
        ]);
        $this->assertIsCreatedResponse($registerResponse);
        $userId = $this->getUuidFromLocation($registerResponse);

        $tokenResponse = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => $email,
            'password' => $password,
        ]);
        $this->assertSame(201, $tokenResponse->getStatusCode());
        $token = \Safe\json_decode((string) $tokenResponse->getBody(), true)['token'];

        return [$userId, $token];
    }

    /**
     * Resolves the user id behind a token, via its Token node's `OWNS` relation (its start is the owning user).
     */
    private function getUserIdForToken(string $token): string
    {
        $tokenResponse = $this->runGetRequest('/token', $token);
        $this->assertIsNodeResponse($tokenResponse, 'Token');
        $tokenId = $this->getBody($tokenResponse)['id'];

        $relatedResponse = $this->runGetRequest(sprintf('/%s/related', $tokenId), $token);
        $this->assertIsCollectionResponse($relatedResponse);
        $relatedData = $this->getBody($relatedResponse);
        foreach ($relatedData['relations'] as $relation) {
            if ('OWNS' === $relation['type']) {
                return $relation['start'];
            }
        }
        $this->fail(sprintf('Unable to determine the user id for token via %s.', $tokenId));
    }

    /**
     * Grants self::TOKEN's user direct READ/CREATE/DELETE access to the given (otherwise unrelated) user by writing
     * the relation straight into the graph, as a test precondition only; the relation actually under test in
     * each scenario is always created afterwards through the real HTTP endpoint. Uses HAS_CREATE_ACCESS/
     * HAS_DELETE_ACCESS rather than OWNS (read access is what handing out access, e.g. `IS_IN_GROUP`, needs on the user) so that each test's cleanup delete of this user doesn't also trigger a
     * real search-access recalculation of the shared fixture user. A minimal Elasticsearch stub document is
     * indexed for each relation too, since the cascading cleanup delete fails if it's missing entirely.
     */
    private function grantOwnershipOf(string $userId): void
    {
        $ownerUserId = $this->getUserIdForToken(self::TOKEN);
        $now = (new DateTimeImmutable())->format(DateTimeImmutable::ATOM);
        foreach (['HAS_READ_ACCESS', 'HAS_CREATE_ACCESS', 'HAS_DELETE_ACCESS'] as $relationType) {
            $newRelationId = Uuid::generate()->toString();
            $result = $this->getCypherClient()->run(
                sprintf(
                    'MATCH (owner:User {id: $ownerUserId}), (target:User {id: $userId}) '.
                    'CREATE (owner)-[r:%s {id: $relationId, createdAt: datetime(), updatedAt: datetime()}]->(target) '.
                    'RETURN r.id AS id',
                    $relationType
                ),
                ['ownerUserId' => $ownerUserId, 'userId' => $userId, 'relationId' => $newRelationId]
            );
            $relationId = $result->first()->get('id');
            $this->assertNotNull($relationId);
            $this->getElasticsearchClient()->index([
                'index' => sprintf('relation_%s', strtolower($relationType)),
                'id' => $relationId,
                'body' => ['createdAt' => $now, 'updatedAt' => $now],
            ]);
        }
    }

    /**
     * Creating a relation requires CREATE access on its start and READ access on its end; defaults to self::TOKEN,
     * which has that for anything it (directly or transitively, via grantOwnershipOf()) owns.
     */
    private function createRelation(string $type, string $startId, string $endId, ?string $token = null): string
    {
        $response = $this->runPostRequest('/', $token ?? self::TOKEN, [
            'type' => $type,
            'start' => $startId,
            'end' => $endId,
        ]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    /**
     * Search access is only eventually consistent with the graph (it is only recalculated once
     * `cron:update-ownership` drains the queue), and Elasticsearch itself only refreshes near-real-time, so this
     * polls briefly rather than asserting on the very first attempt.
     */
    private function assertSearchAccess(string $token, string $elementId, bool $expectedToBeFound): void
    {
        $found = false;
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $response = $this->runPostRequest('/search', $token, [
                'steps' => [
                    [
                        'type' => 'elasticsearch-query-dsl-mixin',
                        'query' => [
                            'ids' => [
                                'values' => [$elementId],
                            ],
                        ],
                        'parameters' => [
                            'nodeTypes' => ['Data'],
                        ],
                    ],
                ],
            ]);
            $this->assertIsSearchResultResponse($response);
            $data = $this->getBody($response);
            $found = false;
            foreach ($data['results']['elements'] as $result) {
                if ($result['id'] === $elementId) {
                    $found = true;
                    break;
                }
            }
            if ($found === $expectedToBeFound) {
                break;
            }
            usleep(300_000);
        }
        $this->assertSame($expectedToBeFound, $found, sprintf(
            'Expected element %s to %sbe found via search for the given token.',
            $elementId,
            $expectedToBeFound ? '' : 'not '
        ));
    }

    public function testNewOwnsEdgeGrantsSearchAccessAndItsDeletionRevokesItAgain(): void
    {
        $this->drainQueue();

        [$newUserId, $newUserToken] = $this->registerUserWithToken('owns');
        $this->grantOwnershipOf($newUserId);
        $elementId = $this->createNode('cron-update-ownership-owns-target');

        $this->assertSearchAccess($newUserToken, $elementId, false);

        $relationId = $this->createRelation('OWNS', $newUserId, $elementId);
        $this->assertGreaterThanOrEqual(1, $this->getQueueMessageCount());

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/updated search access of [1-9]\d* element\(s\)/', $output);
        // settles any further, harmless recalculation this change may have queued (e.g. the newly-accessed
        // element's own redundant recheck) before the next step asserts a delta of zero
        $this->drainQueue();

        $this->assertSearchAccess($newUserToken, $elementId, true);

        // running it again with no further relation changes recomputes the same values (delta zero)
        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('updated search access of 0 element(s)', $output);

        // delete the underlying OWNS relation: the node loses search access for that user again
        $this->deleteNode($relationId);
        $this->assertGreaterThanOrEqual(1, $this->getQueueMessageCount());

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/updated search access of [1-9]\d* element\(s\)/', $output);

        $this->assertSearchAccess($newUserToken, $elementId, false);

        $this->deleteNode($elementId);
        $this->drainQueue();
        $this->deleteNode($newUserId);
        $this->drainQueue();
    }

    /**
     * A plain `IS_IN_GROUP` relation change grants no direct, per-user search access by itself, so this test only
     * covers that the change is queued and drained without error; the actual group-conferred search-access outcome
     * is covered separately below.
     */
    public function testGroupMembershipChangeIsQueuedAndConsumedWithoutError(): void
    {
        $this->drainQueue();

        [$memberUserId] = $this->registerUserWithToken('group-member');
        $this->grantOwnershipOf($memberUserId);

        $groupNodeId = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, [
            'type' => 'Group',
            'data' => ['name' => 'cron-update-ownership-group'],
        ]));

        $this->createRelation('IS_IN_GROUP', $memberUserId, $groupNodeId);
        $this->assertGreaterThanOrEqual(1, $this->getQueueMessageCount());

        $this->drainQueue();

        $this->deleteNode($groupNodeId);
        $this->deleteNode($memberUserId);
        $this->drainQueue();
    }

    /**
     * Covers the actual outcome of group-conferred search access: a group member gains search access to everything
     * the group has `HAS_SEARCH_ACCESS` to, even without ever having created or directly owned it themselves -
     * unlike the direct, per-user case covered above.
     */
    public function testGroupMemberGainsSearchAccessViaGroupHasSearchAccessWithoutOwningOrCreatingTheElement(): void
    {
        $this->drainQueue();

        [$memberUserId, $memberUserToken] = $this->registerUserWithToken('group-search-access-member');
        $this->grantOwnershipOf($memberUserId);

        // created by the owner, not by the member: the member has no OWNS relation to it and is not its `createdBy`
        $elementId = $this->createNode('cron-update-ownership-group-search-access-target');
        $this->assertSearchAccess($memberUserToken, $elementId, false);

        $groupNodeId = $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, [
            'type' => 'Group',
            'data' => ['name' => 'cron-update-ownership-group-search-access-group'],
        ]));
        $this->createRelation('IS_IN_GROUP', $memberUserId, $groupNodeId);
        $relationId = $this->createRelation('HAS_SEARCH_ACCESS', $groupNodeId, $elementId);
        $this->assertGreaterThanOrEqual(1, $this->getQueueMessageCount());

        $this->drainQueue();

        $this->assertSearchAccess($memberUserToken, $elementId, true);

        // revoking the group's HAS_SEARCH_ACCESS relation removes the member's search access again
        $this->deleteNode($relationId);
        $this->assertGreaterThanOrEqual(1, $this->getQueueMessageCount());

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);

        $this->assertSearchAccess($memberUserToken, $elementId, false);

        $this->deleteNode($groupNodeId);
        $this->deleteNode($elementId);
        $this->drainQueue();
        $this->deleteNode($memberUserId);
        $this->drainQueue();
    }

    public function testWebDavMoveUpdatesSearchAccessOfElementsDeepInTheMovedTree(): void
    {
        $this->drainQueue();
        [$userId, $userToken] = $this->registerUserWithToken('webdav-move');
        $this->grantOwnershipOf($userId);

        $createFolder = fn (string $name): string => $this->getUuidFromLocation($this->runPostRequest('/', self::TOKEN, ['type' => 'Folder', 'data' => ['name' => $name]]));
        $sourceId = $createFolder('cron-move-source');
        $targetId = $createFolder('cron-move-target');
        $movedId = $createFolder('moved');
        $nestedId = $createFolder('nested');
        $elementId = $this->createNode('cron-update-ownership-webdav-move');
        $this->createRelation('OWNS', $sourceId, $movedId);
        $this->createRelation('OWNS', $movedId, $nestedId);
        $this->createRelation('OWNS', $nestedId, $elementId);
        $this->createRelation('OWNS', $userId, $targetId);
        $this->drainQueue();
        $this->assertSearchAccess($userToken, $elementId, false);

        $move = fn (string $source, string $target) => $this->runRequest('MOVE', sprintf('/webdav/%s/moved', $source), self::TOKEN, headers: ['Destination' => sprintf('/webdav/%s/moved', $target)]);
        $this->assertSame(201, $move($sourceId, $targetId)->getStatusCode());
        $this->drainQueue();
        $this->assertSearchAccess($userToken, $elementId, true);

        $this->assertSame(201, $move($targetId, $sourceId)->getStatusCode());
        $this->drainQueue();
        $this->assertSearchAccess($userToken, $elementId, false);

        $this->deleteNode($sourceId);
        $this->deleteNode($targetId);
        $this->deleteNode($userId);
        $this->drainQueue();
    }

    public function testDisabledCronLeavesTheQueueUntouched(): void
    {
        $this->drainQueue();
        [$newUserId] = $this->registerUserWithToken('disabled');
        $this->grantOwnershipOf($newUserId);
        $elementId = $this->createNode('cron-update-ownership-disabled');
        $this->createRelation('OWNS', $newUserId, $elementId);
        $messageCount = $this->getQueueMessageCount();
        $this->assertGreaterThanOrEqual(1, $messageCount);

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership', ['DISABLE_CRON' => '1']);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Cron is disabled', $output);
        $this->assertSame($messageCount, $this->getQueueMessageCount());

        $this->deleteNode($elementId);
        $this->deleteNode($newUserId);
        $this->drainQueue();
    }

    public function testUnprocessableMessageIsRequeuedTwiceAndDroppedOnTheThirdTry(): void
    {
        $this->drainQueue();
        // valid JSON, but without any of the ids the command looks for
        $this->publishRawMessage('{"unexpected":"message"}');
        $this->assertSame(1, $this->getQueueMessageCount());

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');
        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(0, $this->getQueueMessageCount());
    }

    public function testMalformedJsonMessageDoesNotBlockValidMessages(): void
    {
        $this->drainQueue();
        $this->publishRawMessage('this is not json');
        [$newUserId] = $this->registerUserWithToken('malformed');
        $this->grantOwnershipOf($newUserId);
        $elementId = $this->createNode('cron-update-ownership-after-malformed-message');
        $this->createRelation('OWNS', $newUserId, $elementId);

        [$exitCode, $output] = $this->runConsoleCommand('cron:update-ownership');

        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/updated search access of [1-9]\d* element\(s\)/', $output);
        // the malformed message is still waiting for its remaining tries; checked by content, not queue depth,
        // since the valid relation change above may also leave its own harmless recalculation queued
        $this->assertTrue($this->queueContainsMessageWithBody('this is not json'));

        $this->deleteNode($elementId);
        $this->deleteNode($newUserId);
        $this->drainQueue();
    }
}
