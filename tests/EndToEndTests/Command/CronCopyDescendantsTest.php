<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use App\Factory\Type\RedisKeyFactory;
use App\Type\RabbitMQQueueType;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * A WebDAV `COPY` of more than `webdav.copy.maxSynchronousElements` elements is finished by `cron:copy-descendants`.
 */
#[Group('test')]
#[Group('command')]
class CronCopyDescendantsTest extends BaseCronTestCase
{
    private const string COPY_TOKEN = 'secret-token:WebDavCopyScenarioAaaa';
    private const string COPY_READER_TOKEN = 'secret-token:WebDavCopyReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ2srVZxUTPOqHmc96X8qr76N4NnYN';
    private const int CHILDREN = 30;

    public function testLargeCopyIsFinishedInTheBackground(): void
    {
        [$sourceName, $targetId] = $this->createLargeFolder();

        $response = $this->copy($sourceName, $targetId);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(sprintf('/webdav/%s/copy/', $targetId), $response->getHeaderLine('Location'));
        // the folder exists right away, its content follows
        $copyIds = $this->getChildIds($targetId);
        $this->assertCount(1, $copyIds);
        $this->assertCount(0, $this->getChildIds($copyIds[0]));

        $this->runCopy();

        $this->assertCount(self::CHILDREN, $this->getChildIds($copyIds[0]));
    }

    public function testCopyStopsIfItsDestinationIsDeleted(): void
    {
        [$sourceName, $targetId] = $this->createLargeFolder();
        $this->assertSame(202, $this->copy($sourceName, $targetId)->getStatusCode());
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/copy/', $targetId), self::COPY_TOKEN));
        $before = $this->countNodesNamed($sourceName.'-child');

        $this->runCopy();

        $this->assertSame($before, $this->countNodesNamed($sourceName.'-child'));
    }

    public function testRunningAJobAgainDoesNotCreateDuplicates(): void
    {
        [$sourceName, $targetId] = $this->createLargeFolder();
        $this->assertSame(202, $this->copy($sourceName, $targetId)->getStatusCode());
        $message = $this->takeQueuedMessage();
        $this->queue($message);
        $this->runCopy();
        $copyId = $this->getChildIds($targetId)[0];
        $children = $this->getChildIds($copyId);
        $this->assertCount(self::CHILDREN, $children);

        // like a job which was interrupted: one element is missing
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $children[0]), self::COPY_TOKEN));
        $this->queue($message);
        $this->queue($message);
        $this->runCopy();

        $this->assertCount(self::CHILDREN, $this->getChildIds($copyId));
        $this->assertSame([$copyId], $this->getChildIds($targetId));
    }

    public function testSourceDeletedWhileQueuedIsLeftOut(): void
    {
        [$sourceName, $targetId, $sourceId] = $this->createLargeFolder();
        $this->assertSame(202, $this->copy($sourceName, $targetId)->getStatusCode());
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $this->getChildIds($sourceId)[0]), self::COPY_TOKEN));

        $this->runCopy();

        $this->assertCount(self::CHILDREN - 1, $this->getChildIds($this->getChildIds($targetId)[0]));
    }

    public function testElementIsCopiedIfAnyOfItsOwnersIs(): void
    {
        [$sourceName, $targetId, $sourceId] = $this->createLargeFolder();
        $firstId = $this->createChild($sourceId, 'first');
        $secondId = $this->createChild($sourceId, 'second');
        $sharedId = $this->createChild($firstId, 'shared');
        // the second owner is one level deeper, so it is reached after the shared folder
        $deepId = $this->createChild($secondId, 'deep');
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::COPY_TOKEN, ['type' => 'OWNS', 'start' => $deepId, 'end' => $sharedId]));
        $this->assertSame(202, $this->copy($sourceName, $targetId)->getStatusCode());
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $firstId), self::COPY_TOKEN));

        $this->runCopy();

        $this->assertSame(1, $this->countCopiesBelow($targetId, ['second', 'deep', 'shared']));
    }

    public function testRevokedReadAccessStopsTheCopyOfTheContent(): void
    {
        [$sourceName, $targetId, $sourceId] = $this->createLargeFolder();
        $readerId = $this->getBody($this->runRequest('GET', '/me', self::COPY_READER_TOKEN))['id'];
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::COPY_TOKEN, ['type' => 'HAS_CREATE_ACCESS', 'start' => $readerId, 'end' => $targetId]));
        $response = $this->runRequest('COPY', sprintf('/webdav/%s/%s', self::ROOT, $sourceName), self::COPY_READER_TOKEN, headers: ['Destination' => sprintf('/webdav/%s/copy', $targetId)]);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getBody());
        // the reader reads the scenario through one relation of its root
        $relationId = $this->getCypherClient()->run('MATCH ({id: $readerId})-[r:HAS_READ_ACCESS]->({id: $rootId}) RETURN r.id AS id', ['readerId' => $readerId, 'rootId' => self::ROOT])->first()->get('id');
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $relationId), self::COPY_TOKEN));
        try {
            $this->runCopy();

            $this->assertCount(0, $this->getChildIds($this->getChildIds($targetId)[0]));
        } finally {
            $this->assertIsCreatedResponse($this->runPostRequest('/', self::COPY_TOKEN, ['type' => 'HAS_READ_ACCESS', 'start' => $readerId, 'end' => self::ROOT]));
        }
    }

    public function testCopyWaitsWhileATypeIsLocked(): void
    {
        [$sourceName, $targetId] = $this->createLargeFolder();
        $this->assertSame(202, $this->copy($sourceName, $targetId)->getStatusCode());
        $key = (string) (new RedisKeyFactory())->getTypeWriteLockRedisKey('Folder');
        $this->getRedisClient()->set($key, 'test', 'PX', 60000);
        try {
            // more often than a failing message is tried
            for ($i = 0; $i < 4; ++$i) {
                $this->runCopy();
            }
            $this->assertCount(0, $this->getChildIds($this->getChildIds($targetId)[0]));
        } finally {
            $this->getRedisClient()->del([$key]);
        }

        $this->runCopy();

        $this->assertCount(self::CHILDREN, $this->getChildIds($this->getChildIds($targetId)[0]));
    }

    /**
     * @param list<string> $names names of the folders below the copy
     */
    private function countCopiesBelow(string $targetId, array $names): int
    {
        $ids = $this->getChildIds($targetId);
        foreach ($names as $name) {
            $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $ids[0]), self::COPY_TOKEN));
            $ids = array_values(array_column(array_filter($body['nodes'], static fn (array $node): bool => $node['data']['name'] === $name), 'id'));
            if ([] === $ids) {
                return 0;
            }
        }

        return count($ids);
    }

    private function takeQueuedMessage(): string
    {
        $channel = $this->getQueueConnection()->channel();
        $message = $channel->basic_get(RabbitMQQueueType::WEBDAV_COPY_QUEUE->value, true);
        $this->assertNotNull($message);
        $channel->close();

        return $message->getBody();
    }

    private function queue(string $message): void
    {
        $channel = $this->getQueueConnection()->channel();
        $channel->basic_publish(new AMQPMessage($message), '', RabbitMQQueueType::WEBDAV_COPY_QUEUE->value);
        $channel->close();
    }

    private function getQueueConnection(): AMQPStreamConnection
    {
        $parts = \Safe\parse_url($_ENV['RABBITMQ_AUTH']);

        return new AMQPStreamConnection($parts['host'], $parts['port'], $parts['user'], $parts['pass']);
    }

    /**
     * @return array{string, string, string} name of the source folder below the root, id of the folder to copy into, id of the
     *                                       source folder
     */
    private function createLargeFolder(): array
    {
        $name = 'large-'.bin2hex(random_bytes(6));
        $sourceId = $this->createChild(self::ROOT, $name);
        for ($i = 0; $i < self::CHILDREN; ++$i) {
            $this->createChild($sourceId, $name.'-child');
        }

        return [$name, $this->createChild(self::ROOT, $name.'-target'), $sourceId];
    }

    private function createChild(string $parentId, string $name): string
    {
        $response = $this->runPostRequest(sprintf('/%s', $parentId), self::COPY_TOKEN, ['type' => 'Folder', 'data' => ['name' => $name]]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function copy(string $sourceName, string $targetId): ResponseInterface
    {
        return $this->runRequest('COPY', sprintf('/webdav/%s/%s', self::ROOT, $sourceName), self::COPY_TOKEN, headers: ['Destination' => sprintf('/webdav/%s/copy', $targetId)]);
    }

    /**
     * @return array<string>
     */
    private function getChildIds(string $parentId): array
    {
        $body = $this->getBody($this->runRequest('GET', sprintf('/%s/children?pageSize=100', $parentId), self::COPY_TOKEN));

        return array_column($body['nodes'], 'id');
    }

    private function countNodesNamed(string $name): int
    {
        return $this->getCypherClient()->run('MATCH (n:Folder {name: $name}) RETURN count(n) AS count', ['name' => $name])->first()->get('count');
    }

    private function runCopy(): void
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:copy-descendants --drain');
        $this->assertSame(0, $exitCode, $output);
    }
}
