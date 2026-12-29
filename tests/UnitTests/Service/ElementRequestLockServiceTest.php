<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementRequestLockService;
use App\Service\RequestIdService;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use RuntimeException;

#[Small]
#[CoversClass(ElementRequestLockService::class)]
class ElementRequestLockServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string REQUEST_ID = '02IiNr0G8viOVKjn71oeH0BK5KarxzLjlnY4f';

    private function buildRequestIdService(string $requestId = self::REQUEST_ID): RequestIdService
    {
        $requestIdService = $this->prophesize(RequestIdService::class);
        $requestIdService->getRequestId()->willReturn(Uuid::fromString($requestId));

        return $requestIdService->reveal();
    }

    public function testAcquireSetsKeyWithNxAndTtlAndReturnsTheRequestIdAsToken(): void
    {
        $elementId = Uuid::generate();
        $redis = $this->prophesize(Client::class);
        $redis->set(
            'lock:element-request:'.$elementId->toString(),
            self::REQUEST_ID,
            'PX',
            ElementRequestLockService::TTL_IN_MILLISECONDS,
            'NX'
        )->shouldBeCalledOnce()->willReturn('OK');

        $token = (new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $this->createStub(\Psr\Log\LoggerInterface::class)))->acquire($elementId);

        $this->assertSame(self::REQUEST_ID, $token);
    }

    public function testAcquireReturnsNullIfAlreadyLocked(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->set(Argument::cetera())->willReturn(null);

        $this->assertNull((new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $this->createStub(\Psr\Log\LoggerInterface::class)))->acquire(Uuid::generate()));
    }

    public function testReleaseComparesTokenBeforeDeleting(): void
    {
        $elementId = Uuid::generate();
        $key = 'lock:element-request:'.$elementId->toString();
        $redis = $this->prophesize(Client::class);
        $redis->get($key)->shouldBeCalledOnce()->willReturn('my-token');
        $redis->del([$key])->shouldBeCalledOnce();

        (new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $this->createStub(\Psr\Log\LoggerInterface::class)))->release($elementId, 'my-token');
    }

    public function testReleaseDoesNotDeleteWhenTokenDoesNotMatch(): void
    {
        $elementId = Uuid::generate();
        $key = 'lock:element-request:'.$elementId->toString();
        $redis = $this->prophesize(Client::class);
        $redis->get($key)->shouldBeCalledOnce()->willReturn('someone-elses-token');
        $redis->del(Argument::cetera())->shouldNotBeCalled();

        (new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $this->createStub(\Psr\Log\LoggerInterface::class)))->release($elementId, 'my-token');
    }

    public function testRefreshManyOnlyExtendsTheLocksWhichAreStillHeld(): void
    {
        [$held, $lost] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $redis = $this->prophesize(Client::class);
        $redis->pipeline(Argument::any())->willReturn(['my-token', 'someone-elses-token'], [1]);
        $service = new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $this->createStub(\Psr\Log\LoggerInterface::class));

        $this->assertSame([$held => 'my-token'], $service->refreshMany([$held => 'my-token', $lost => 'my-token'], 1000));
    }

    public function testReleaseManyDoesNotThrowIfRedisIsGone(): void
    {
        $redis = $this->prophesize(Client::class);
        $redis->get(Argument::any())->willThrow(new RuntimeException('redis is gone'));
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        (new ElementRequestLockService($redis->reveal(), new RedisKeyFactory(), $this->buildRequestIdService(), $logger))->releaseMany([Uuid::generate()->toString() => 'my-token']);
    }
}
