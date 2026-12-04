<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Factory\Type\RedisKeyFactory;
use App\Service\Schema\MigrationLockService;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(MigrationLockService::class)]
class MigrationLockServiceTest extends TestCase
{
    use ProphecyTrait;

    public function testAcquireSetsKeyWithNxAndTtlAndReturnsToken(): void
    {
        $id = Uuid::generate();
        $redis = $this->prophesize(Client::class);
        $redis->set('lock:migration:'.$id->toString(), Argument::type('string'), 'PX', MigrationLockService::TTL_IN_MILLISECONDS, 'NX')->shouldBeCalledOnce()->willReturn('OK');

        $this->assertIsString((new MigrationLockService($redis->reveal(), new RedisKeyFactory()))->acquire($id));
    }

    public function testAcquireReturnsNullIfLocked(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->set(Argument::cetera())->willReturn(null);

        $this->assertNull((new MigrationLockService($redis->reveal(), new RedisKeyFactory()))->acquire(Uuid::generate()));
    }

    public function testRefreshExtendsTheExpiryOnlyForTheOwner(): void
    {
        $id = Uuid::generate();
        $redis = $this->prophesize(Client::class);
        $redis->eval(Argument::containingString("redis.call('get', KEYS[1]) == ARGV[1]"), 1, 'lock:migration:'.$id->toString(), 'mine', (string) MigrationLockService::TTL_IN_MILLISECONDS)->willReturn(1, 0);
        $service = new MigrationLockService($redis->reveal(), new RedisKeyFactory());

        $this->assertTrue($service->refresh($id, 'mine'));
        $this->assertFalse($service->refresh($id, 'mine'));
    }

    public function testIsHeldBy(): void
    {
        $id = Uuid::generate();
        $redis = $this->prophesize(Client::class);
        $redis->get('lock:migration:'.$id->toString())->willReturn('mine', 'other');
        $service = new MigrationLockService($redis->reveal(), new RedisKeyFactory());

        $this->assertTrue($service->isHeldBy($id, 'mine'));
        $this->assertFalse($service->isHeldBy($id, 'mine'));
    }

    public function testIsLocked(): void
    {
        $id = Uuid::generate();
        $redis = $this->prophesize(Client::class);
        $redis->get('lock:migration:'.$id->toString())->willReturn('token', null);
        $service = new MigrationLockService($redis->reveal(), new RedisKeyFactory());

        $this->assertTrue($service->isLocked($id));
        $this->assertFalse($service->isLocked($id));
    }

    public function testReleaseOnlyDeletesTheLockOfTheOwner(): void
    {
        $id = Uuid::generate();
        $key = 'lock:migration:'.$id->toString();
        $redis = $this->prophesize(Client::class);
        $redis->get($key)->willReturn('mine', 'other');
        $redis->del([$key])->shouldBeCalledOnce();
        $service = new MigrationLockService($redis->reveal(), new RedisKeyFactory());

        $service->release($id, 'mine');
        $service->release($id, 'mine');
    }
}
