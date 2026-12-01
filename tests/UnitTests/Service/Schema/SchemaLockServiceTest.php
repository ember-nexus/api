<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use App\Service\Schema\SchemaLockService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(SchemaLockService::class)]
class SchemaLockServiceTest extends TestCase
{
    use ProphecyTrait;

    public function testAcquireSetsKeyWithNxAndTtlAndReturnsToken(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->set('lock:schema:Book', Argument::that(fn ($token) => is_string($token) && 32 === strlen($token)), 'PX', SchemaLockService::TTL_IN_MILLISECONDS, 'NX')->shouldBeCalledOnce()->willReturn('OK');

        $this->assertIsString((new SchemaLockService($redis->reveal(), new RedisKeyFactory()))->acquire('Book'));
    }

    public function testAcquireGivesUpAfterTheWaitingTime(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->set(Argument::cetera())->willReturn(null);

        $this->assertNull((new SchemaLockService($redis->reveal(), new RedisKeyFactory(), 0))->acquire('Book'));
    }

    public function testAcquireWaitsForTheLockToBeFree(): void
    {
        $redis = $this->prophesize(Client::class);
        $calls = 0;
        $redis->set(Argument::cetera())->will(function () use (&$calls) {
            return ++$calls < 3 ? null : 'OK';
        });

        $this->assertIsString((new SchemaLockService($redis->reveal(), new RedisKeyFactory(), 1000))->acquire('Book'));
        $this->assertSame(3, $calls);
    }

    public function testReleaseDeletesTheLockOfTheOwner(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->get('lock:schema:Book')->willReturn('mine');
        $redis->del(['lock:schema:Book'])->shouldBeCalledOnce();

        (new SchemaLockService($redis->reveal(), new RedisKeyFactory()))->release('Book', 'mine');
    }

    public function testReleaseKeepsTheLockOfSomebodyElse(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->get('lock:schema:Book')->willReturn('other');
        $redis->del(Argument::any())->shouldNotBeCalled();

        (new SchemaLockService($redis->reveal(), new RedisKeyFactory()))->release('Book', 'mine');
    }

    public function testRefreshExtendsTheLockOfTheOwner(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->eval(Argument::containingString('pexpire'), 1, 'lock:schema:Book', 'mine', (string) SchemaLockService::TTL_IN_MILLISECONDS)->shouldBeCalledOnce()->willReturn(1);

        $this->assertTrue((new SchemaLockService($redis->reveal(), new RedisKeyFactory()))->refresh('Book', 'mine'));
    }

    public function testRefreshReportsALostLock(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->eval(Argument::cetera())->willReturn(0);

        $this->assertFalse((new SchemaLockService($redis->reveal(), new RedisKeyFactory()))->refresh('Book', 'mine'));
    }
}
