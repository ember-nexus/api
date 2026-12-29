<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\ExternalId;

use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementTypeService;
use App\Service\ExternalId\ExternalIdService;
use App\Service\ExternalId\ExternalIdStore;
use App\Service\RequestIdService;
use App\Type\ExternalId;
use App\Type\ExternalIdClaim;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(ExternalIdService::class)]
class ExternalIdServiceTest extends TestCase
{
    public function testAFailedClaimLeavesNoMappingsAndLocks(): void
    {
        $externalId = ExternalId::fromKey(Uuid::generate(), ['42']);
        $store = $this->createMock(ExternalIdStore::class);
        // some of the mappings can be inserted already, e.g. if MongoDB rejects only one of them
        $store->method('insertPending')->willThrowException(new RuntimeException('MongoDB is gone'));
        $store->expects($this->once())->method('delete')->with($this->callback(
            static fn (array $elementIds): bool => [$externalId->toString()] === array_keys($elementIds)
        ));

        $this->expectException(RuntimeException::class);
        $this->service($store)->claim([$externalId]);
    }

    public function testCompletingDoesNotFailIfTheMappingsCanNotBeMarked(): void
    {
        $store = $this->createStub(ExternalIdStore::class);
        $store->method('markDone')->willThrowException(new RuntimeException('MongoDB is gone'));
        $claim = new ExternalIdClaim(ExternalId::fromKey(Uuid::generate(), ['42']), Uuid::generate());

        // the first pipeline reads who holds the lock
        $this->service($store, 1)->complete([$claim]);
    }

    /**
     * The service of a request which holds the lock of its only external id, and releases it.
     */
    private function service(ExternalIdStore $store, int $pipelines = 2): ExternalIdService
    {
        $token = Uuid::generate();
        $requestIdService = $this->createStub(RequestIdService::class);
        $requestIdService->method('getRequestId')->willReturn($token);

        // claiming takes the lock before it reads who holds it
        $redisClient = $this->getMockBuilder(RedisClient::class)->disableOriginalConstructor()->onlyMethods(['pipeline', '__call'])->getMock();
        $redisClient->expects($this->exactly($pipelines))->method('pipeline')->willReturnOnConsecutiveCalls(
            ...array_slice([['OK'], [$token->toString()]], -$pipelines)
        );
        $redisClient->expects($this->once())->method('__call')->with('del', $this->anything());

        return new ExternalIdService(
            $store,
            $this->createStub(ElementTypeService::class),
            $redisClient,
            new RedisKeyFactory(),
            $requestIdService,
            $this->createStub(LoggerInterface::class),
            new Client409ConflictExceptionFactory($this->createStub(UrlGeneratorInterface::class)),
        );
    }
}
