<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerCleanupService;
use App\Service\Worker\WorkerQueueService;
use App\Type\RedisPrefixType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use RuntimeException;

#[Small]
#[CoversClass(WorkerCleanupService::class)]
class WorkerCleanupServiceTest extends TestCase
{
    use ProphecyTrait;

    public function testADeletionSucceedsAndIsRememberedWithoutRabbitMq(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->zadd(RedisPrefixType::WORKERS_DELETED->value, Argument::withKey('worker-1'))->shouldBeCalled();
        $redis->scan(Argument::cetera())->willReturn(['0', ['workers:pending:worker-1:element']]);
        $redis->del(['workers:pending:worker-1:element'])->shouldBeCalled();
        $redis->del(Argument::containing(RedisPrefixType::WORKERS_INPROGRESS->value.'worker-1'))->shouldBeCalled();
        $redis->zrem(Argument::cetera())->shouldNotBeCalled();
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->deleteWorkerQueues('worker-1')->willThrow(new RuntimeException('broker down'));

        (new WorkerCleanupService($redis->reveal(), $queue->reveal(), new NullLogger()))->workerDeleted('worker-1');
    }

    /**
     * @return array<string, array{int, bool, bool}> age of the deletion, whether the broker fails, whether it is forgotten
     */
    public static function retries(): array
    {
        return [
            'recent' => [10, false, false],
            'old' => [WorkerCleanupService::RETENTION_IN_SECONDS + 10, false, true],
            'old but failing' => [WorkerCleanupService::RETENTION_IN_SECONDS + 10, true, false],
        ];
    }

    #[DataProvider('retries')]
    public function testDeletedWorkersAreCleanedAgainAndForgottenLater(int $age, bool $fails, bool $forgotten): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->zscore(RedisPrefixType::WORKERS_DELETED->value, 'worker-1')->willReturn((string) (time() - $age));
        $redis->scan(Argument::cetera())->willReturn(['0', []]);
        $redis->del(Argument::cetera())->willReturn(1);
        $queue = $this->prophesize(WorkerQueueService::class);
        $deletion = $queue->deleteWorkerQueues('worker-1');
        $deletion->shouldBeCalled();
        if ($fails) {
            $deletion->willThrow(new RuntimeException('broker down'));
        }
        $zrem = $redis->zrem(RedisPrefixType::WORKERS_DELETED->value, 'worker-1');
        $forgotten ? $zrem->shouldBeCalled()->willReturn(1) : $zrem->shouldNotBeCalled();

        (new WorkerCleanupService($redis->reveal(), $queue->reveal(), new NullLogger()))->cleanDeletedWorker('worker-1');
    }
}
