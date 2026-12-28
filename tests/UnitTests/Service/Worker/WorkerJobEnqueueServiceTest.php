<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerJobEnqueueService;
use App\Service\Worker\WorkerMetricsService;
use App\Service\Worker\WorkerQueueService;
use App\Type\RedisPrefixType;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;
use RuntimeException;

#[Small]
#[CoversClass(WorkerJobEnqueueService::class)]
class WorkerJobEnqueueServiceTest extends TestCase
{
    use ProphecyTrait;

    private const array SOURCE = ['elementId' => 'element-1', 'elementType' => 'File', 'event' => 'postUpdate', 'changes' => ['file']];

    private function buildConfiguration(): EmberNexusConfiguration
    {
        $configuration = new EmberNexusConfiguration();
        $configuration->setWorkers(new WorkersConfiguration(startWindowInSeconds: 100));

        return $configuration;
    }

    public function testAJobIsPublishedAndTheElementIsMarkedAsPending(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::that(static fn (string $key): bool => RedisPrefixType::WORKERS_PENDING->value.'worker-1:element-1' === $key), Argument::type('string'), 'EX', 100, 'NX')->shouldBeCalled()->willReturn('OK');
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->publishJob('worker-1', 'normal', Argument::that(static fn (array $message): bool => 'element-1' === $message['elementId']
            && 'File' === $message['elementType']
            && ['type' => 'postUpdate', 'changes' => ['file']] === $message['event']
            && 1 === $message['attempt']
            && ['worker-2'] === $message['candidates']
            && 'normal' === $message['priority']
            && is_string($message['jobId'])))->shouldBeCalled();
        $metrics = $this->prophesize(WorkerMetricsService::class);

        $service = new WorkerJobEnqueueService($redis->reveal(), $queue->reveal(), $metrics->reveal(), $this->buildConfiguration(), new NullLogger());
        $jobIds = $service->enqueue(self::SOURCE, [['workerId' => 'worker-1', 'candidates' => ['worker-2']]]);

        self::assertCount(1, $jobIds);
    }

    public function testADeletionIsNotMergedIntoAWaitingJobOfAnEarlierEvent(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->set(RedisPrefixType::WORKERS_PENDING->value.'worker-1:element-1:delete', Argument::cetera())->shouldBeCalled()->willReturn('OK');
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->publishJob(Argument::cetera())->shouldBeCalled();
        $metrics = $this->prophesize(WorkerMetricsService::class);

        $service = new WorkerJobEnqueueService($redis->reveal(), $queue->reveal(), $metrics->reveal(), $this->buildConfiguration(), new NullLogger());

        self::assertCount(1, $service->enqueue([...self::SOURCE, 'event' => 'postDelete'], [['workerId' => 'worker-1', 'candidates' => []]]));
    }

    public function testAJobForAWaitingElementIsMerged(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::cetera())->willReturn(null);
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->publishJob(Argument::cetera())->shouldNotBeCalled();
        $metrics = $this->prophesize(WorkerMetricsService::class);
        $metrics->record('worker-1', WorkerMetricsService::MERGED)->shouldBeCalled();

        $service = new WorkerJobEnqueueService($redis->reveal(), $queue->reveal(), $metrics->reveal(), $this->buildConfiguration(), new NullLogger());

        self::assertSame([], $service->enqueue(self::SOURCE, [['workerId' => 'worker-1', 'candidates' => []]]));
    }

    public function testTheMarkIsRemovedAgainIfThePublishingFails(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::cetera())->willReturn('OK');
        $redis->del(RedisPrefixType::WORKERS_PENDING->value.'worker-1:element-1')->shouldBeCalled();
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->publishJob(Argument::cetera())->willThrow(new RuntimeException('broker down'));
        $metrics = $this->prophesize(WorkerMetricsService::class);

        $service = new WorkerJobEnqueueService($redis->reveal(), $queue->reveal(), $metrics->reveal(), $this->buildConfiguration(), new NullLogger());

        $this->expectException(RuntimeException::class);
        $service->enqueue(self::SOURCE, [['workerId' => 'worker-1', 'candidates' => []]]);
    }

    public function testThePriorityDecidesTheQueue(): void
    {
        $redis = $this->prophesize(RedisClient::class);
        $redis->set(Argument::cetera())->willReturn('OK');
        $queue = $this->prophesize(WorkerQueueService::class);
        $queue->publishJob('worker-1', 'low', Argument::any())->shouldBeCalled();
        $metrics = $this->prophesize(WorkerMetricsService::class);

        $service = new WorkerJobEnqueueService($redis->reveal(), $queue->reveal(), $metrics->reveal(), $this->buildConfiguration(), new NullLogger());
        $service->enqueue(self::SOURCE, [['workerId' => 'worker-1', 'candidates' => []]], WorkersConfiguration::PRIORITY_LOW);
    }
}
