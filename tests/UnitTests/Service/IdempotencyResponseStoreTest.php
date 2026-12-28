<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Factory\Type\RedisKeyFactory;
use App\Service\IdempotencyResponseStore;
use App\Service\Mphf\SystemBucketService;
use App\Type\IdempotencyRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(IdempotencyResponseStore::class)]
class IdempotencyResponseStoreTest extends TestCase
{
    use ProphecyTrait;

    // long enough that the epoch does not change while the tests run
    private const int TTL = 1_000_000_000;
    private const string HASH = 'abcdef';

    private function createStore(?RedisClient $redisClient = null, ?SystemBucketService $systemBucketService = null): IdempotencyResponseStore
    {
        return new IdempotencyResponseStore(
            $redisClient ?? $this->prophesize(RedisClient::class)->reveal(),
            new RedisKeyFactory(),
            $systemBucketService ?? $this->prophesize(SystemBucketService::class)->reveal(),
            self::TTL
        );
    }

    private function getObjectKey(int $epoch): string
    {
        return sprintf('idempotency/%d/ab/abcdef.json', $epoch);
    }

    public function testUnknownKeyIsNotLookedUpInTheBucket(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('eval', [Argument::cetera()])->willReturn([0, 0, 0]);
        $systemBucketService = $this->prophesize(SystemBucketService::class);
        $systemBucketService->get(Argument::any())->shouldNotBeCalled();

        $this->assertNull($this->createStore($redisClient->reveal(), $systemBucketService->reveal())->find(self::HASH));
    }

    public function testSavedResponseIsFoundInThePreviousEpoch(): void
    {
        $stored = null;
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('eval', [Argument::cetera()])->willReturn([0, 1, 0]);
        $systemBucketService = $this->prophesize(SystemBucketService::class);
        $epoch = $this->createStore()->getCurrentEpoch();
        $systemBucketService->put($this->getObjectKey($epoch), Argument::type('string'))->will(function (array $args) use (&$stored) {
            $stored = $args[1];
        });
        $systemBucketService->get($this->getObjectKey($epoch - 1))->will(function () use (&$stored) {
            return $stored;
        });
        $store = $this->createStore($redisClient->reveal(), $systemBucketService->reveal());

        $store->save(self::HASH, new IdempotencyRecord('fingerprint', 201, ['Location' => '/abc'], 'body'));
        $record = $store->find(self::HASH);

        $this->assertNotNull($record);
        $this->assertSame('fingerprint', $record->getFingerprint());
        $this->assertSame(201, $record->getStatus());
        $this->assertSame(['Location' => '/abc'], $record->getHeaders());
        $this->assertSame('body', $record->getBody());
    }

    public function testFalsePositiveOfTheFilterIsNoResponse(): void
    {
        $redisClient = $this->prophesize(RedisClient::class);
        $redisClient->__call('eval', [Argument::cetera()])->willReturn([1, 0, 0]);
        $systemBucketService = $this->prophesize(SystemBucketService::class);
        $systemBucketService->get(Argument::any())->willReturn(null)->shouldBeCalledOnce();

        $this->assertNull($this->createStore($redisClient->reveal(), $systemBucketService->reveal())->find(self::HASH));
    }

    public function testOnlyEpochsWhichAreNotReadAreDeleted(): void
    {
        $epoch = $this->createStore()->getCurrentEpoch();
        $folder = static fn (int $epoch): string => sprintf('idempotency/%d/', $epoch);
        $systemBucketService = $this->prophesize(SystemBucketService::class);
        $systemBucketService->listFolders('idempotency/')->willReturn([$folder($epoch - 2), $folder($epoch - 1), $folder($epoch), $folder($epoch + 1), $folder($epoch + 500)]);
        $systemBucketService->deleteByPrefix($folder($epoch - 2), null)->willReturn(3)->shouldBeCalledOnce();
        $systemBucketService->deleteByPrefix($folder($epoch + 500), null)->willReturn(2)->shouldBeCalledOnce();

        $this->assertSame(5, $this->createStore(null, $systemBucketService->reveal())->deleteExpired());
    }
}
