<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Exception\Server503ServiceUnavailableException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server503ServiceUnavailableExceptionFactory;
use App\Service\ElementManager;
use App\Service\ElementToRawService;
use App\Service\Jwt\JwtService;
use App\Service\Lock\ElementLockService;
use App\Service\Rendition\RenditionService;
use App\Service\Worker\WorkerEngineService;
use App\Service\Worker\WorkerJobEnqueueService;
use App\Service\Worker\WorkerJobService;
use App\Service\Worker\WorkerMetricsService;
use App\Service\Worker\WorkerQueueService;
use App\Service\Worker\WorkerService;
use App\Type\Lock\ElementLock;
use App\Type\Lock\LockScope;
use App\Type\RedisPrefixType;
use App\Type\Uuid;
use App\Type\Worker\JobScope;
use App\Type\Worker\WorkerDefinition;
use App\Type\Worker\WorkerQueueMessage;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

#[Small]
#[CoversClass(WorkerJobService::class)]
class WorkerJobServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string WORKER_ID = '02IiNr0GQcGtM1AUkwNCDW30kJxbri8BJzFXu';
    private const string USER_ID = '02IiNr0GQcGtM19DVJl3nMjW3YYPJDLsaAR4Q';
    private const string ELEMENT_ID = '02IiNr0GQcGtM1As86xL4wWG00WZbffd0BHzF';

    private ObjectProphecy $redis;
    private ObjectProphecy $queue;
    private ObjectProphecy $engine;
    private ObjectProphecy $enqueue;
    private ObjectProphecy $metrics;
    private ObjectProphecy $workers;
    private ObjectProphecy $elements;
    private ObjectProphecy $jwt;
    private ObjectProphecy $locks;

    protected function setUp(): void
    {
        $this->redis = $this->prophesize(RedisClient::class);
        $this->queue = $this->prophesize(WorkerQueueService::class);
        $this->engine = $this->prophesize(WorkerEngineService::class);
        $this->enqueue = $this->prophesize(WorkerJobEnqueueService::class);
        $this->metrics = $this->prophesize(WorkerMetricsService::class);
        $this->workers = $this->prophesize(WorkerService::class);
        $this->elements = $this->prophesize(ElementManager::class);
        $this->jwt = $this->prophesize(JwtService::class);
        $this->locks = $this->prophesize(ElementLockService::class);
        $this->locks->getEffectiveLocks(Argument::any())->willReturn([]);
    }

    private function createService(): WorkerJobService
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://example.com/error');

        return new WorkerJobService(
            $this->redis->reveal(),
            $this->queue->reveal(),
            $this->engine->reveal(),
            $this->enqueue->reveal(),
            $this->metrics->reveal(),
            $this->workers->reveal(),
            $this->elements->reveal(),
            $this->prophesize(ElementToRawService::class)->reveal(),
            $this->locks->reveal(),
            $this->createStub(RenditionService::class),
            $this->jwt->reveal(),
            new EmberNexusConfiguration(),
            new NullLogger(),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
            new Server503ServiceUnavailableExceptionFactory($urlGenerator->reveal(), new ParameterBag(['kernel.environment' => 'test'])),
        );
    }

    private function createWorker(): WorkerDefinition
    {
        return new WorkerDefinition(Uuid::fromString(self::WORKER_ID), 'worker', null, true, 0, null, ['update'], ['File'], null, Uuid::fromString(self::USER_ID));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createMessage(array $overrides = [], ?ObjectProphecy &$channel = null): WorkerQueueMessage
    {
        $channel = $this->prophesize(AMQPChannel::class);
        $message = $this->prophesize(AMQPMessage::class);
        $message->getDeliveryTag()->willReturn(1);

        return new WorkerQueueMessage($channel->reveal(), $message->reveal(), [
            'jobId' => 'job-1',
            'elementId' => self::ELEMENT_ID,
            'elementType' => 'File',
            'event' => ['type' => 'update', 'changes' => []],
            'definedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'attempt' => 1,
            ...$overrides,
        ]);
    }

    private function provideQueuedMessage(WorkerQueueMessage $message): void
    {
        $this->jwt->canSign()->willReturn(true);
        $this->queue->countJobs(self::WORKER_ID)->willReturn(['high' => 0, 'normal' => 1, 'low' => 0]);
        $this->engine->pickPriority(Argument::cetera())->willReturn('normal');
        $this->queue->get(Argument::any())->willReturn($message);
    }

    public function testWithoutSigningKeyNoMessageIsTaken(): void
    {
        $this->jwt->canSign()->willReturn(false);
        $this->queue->get(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Server503ServiceUnavailableException::class);
        $this->createService()->next($this->createWorker());
    }

    public function testTheMarkIsClearedBeforeTheElementIsRead(): void
    {
        $this->provideQueuedMessage($this->createMessage());
        $cleared = false;
        $this->redis->eval(Argument::type('string'), 1, RedisPrefixType::WORKERS_PENDING->value.self::WORKER_ID.':'.self::ELEMENT_ID, 'job-1')->will(function () use (&$cleared): int {
            $cleared = true;

            return 1;
        });
        $this->elements->getElement(Argument::any())->will(function () use (&$cleared): never {
            throw new RuntimeException($cleared ? 'cleared first' : 'read first');
        });

        $this->queue->publishJob(Argument::cetera())->shouldBeCalled();

        $this->expectExceptionMessage('cleared first');
        $this->createService()->next($this->createWorker());
    }

    public function testAJobWhichCanNotBeHandedOutGoesToTheEndOfItsQueue(): void
    {
        $channel = null;
        $this->provideQueuedMessage($this->createMessage(channel: $channel));
        $this->elements->getElement(Argument::any())->willThrow(new RuntimeException('broken element'));
        $this->queue->publishJob(self::WORKER_ID, 'normal', Argument::that(static fn (array $data): bool => 1 === $data['startFailures']))->shouldBeCalled();
        $this->queue->publishDead(Argument::cetera())->shouldNotBeCalled();
        $channel->basic_ack(1)->shouldBeCalled();
        $channel->close()->shouldBeCalled();

        $this->expectExceptionMessage('broken element');
        $this->createService()->next($this->createWorker());
    }

    public function testAJobWhichRepeatedlyCanNotBeHandedOutBecomesADeadLetter(): void
    {
        $this->provideQueuedMessage($this->createMessage(['startFailures' => WorkerJobService::MAX_START_ATTEMPTS - 1]));
        $this->elements->getElement(Argument::any())->willThrow(new RuntimeException('broken element'));
        $this->queue->publishJob(Argument::cetera())->shouldNotBeCalled();
        $this->queue->publishDead(self::WORKER_ID, Argument::that(static fn (array $data): bool => is_int($data['deadAt']) && 0 === $data['replays']))->shouldBeCalled();
        $this->metrics->record(self::WORKER_ID, WorkerMetricsService::DEAD)->shouldBeCalled();

        $this->expectExceptionMessage('broken element');
        $this->createService()->next($this->createWorker());
    }

    private function provideStartedJob(): JobScope
    {
        $this->redis->hgetall(RedisPrefixType::WORKERS_JOB->value.'job-1')->willReturn([
            'state' => WorkerJobService::STATE_STARTED,
            'worker' => self::WORKER_ID,
            'attempt' => '1',
            'element' => self::ELEMENT_ID,
            'elementType' => 'File',
            'candidates' => '[]',
            'message' => '{"jobId":"job-1"}',
        ]);
        $this->redis->eval(Argument::cetera())->willReturn(1);

        return new JobScope('job-1', self::WORKER_ID, 1, Uuid::fromString(self::USER_ID), [self::ELEMENT_ID]);
    }

    /**
     * @return array<string, array{callable(WorkerJobService, JobScope): mixed}>
     */
    public static function outcomes(): array
    {
        return [
            'retry' => [static fn (WorkerJobService $service, JobScope $scope) => $service->fail($scope, true, null, null)],
            'dead letter' => [static fn (WorkerJobService $service, JobScope $scope) => $service->fail($scope, false, null, null)],
        ];
    }

    #[DataProvider('outcomes')]
    public function testAJobStaysStartedIfItsOutcomeCanNotBePublished(callable $report): void
    {
        $scope = $this->provideStartedJob();
        $this->queue->publishReminder(Argument::cetera())->willThrow(new RuntimeException('broker down'));
        $this->queue->publishDead(Argument::cetera())->willThrow(new RuntimeException('broker down'));
        $this->redis->hset(RedisPrefixType::WORKERS_JOB->value.'job-1', 'state', WorkerJobService::STATE_STARTED)->shouldBeCalled();
        $this->redis->srem(Argument::cetera())->shouldNotBeCalled();
        $this->metrics->record(Argument::cetera())->shouldNotBeCalled();

        $this->expectExceptionMessage('broker down');
        $report($this->createService(), $scope);
    }

    public function testADeclinedJobStaysStartedIfTheCandidateCanNotBeReached(): void
    {
        $scope = $this->provideStartedJob();
        $this->workers->find(Argument::any())->willThrow(new RuntimeException('database down'));
        $this->redis->hgetall(RedisPrefixType::WORKERS_JOB->value.'job-1')->willReturn([
            'state' => WorkerJobService::STATE_STARTED, 'worker' => self::WORKER_ID, 'attempt' => '1', 'candidates' => '["other"]', 'message' => '{}',
        ]);
        $this->redis->hset(RedisPrefixType::WORKERS_JOB->value.'job-1', 'state', WorkerJobService::STATE_STARTED)->shouldBeCalled();

        $this->expectException(Throwable::class);
        $this->createService()->decline($scope, null);
    }

    public function testRemindersOfDeletedWorkersDiscardTheJob(): void
    {
        $this->provideStartedJob();
        $this->workers->find(self::WORKER_ID)->willReturn(null);
        $this->queue->publishReminder(Argument::cetera())->shouldNotBeCalled();
        $this->redis->del(RedisPrefixType::WORKERS_JOB->value.'job-1')->shouldBeCalled();

        $this->createService()->handleReminder(['jobId' => 'job-1', 'attempt' => 1]);
    }

    private function lock(): ElementLock
    {
        return new ElementLock('token', Uuid::fromString(self::USER_ID), LockScope::EXCLUSIVE, null, 60, time() + 60);
    }

    public function testAJobOfALockedElementIsHeldBackAndKeepsItsPendingKey(): void
    {
        $message = $this->createMessage([], $channel);
        $this->provideQueuedMessage($message);
        // after the held back job the queue is empty
        $this->engine->pickPriority(Argument::cetera())->willReturn('normal', null);
        $this->locks->getEffectiveLocks(Argument::any())->willReturn([$this->lock()]);
        $this->redis->eval(Argument::cetera())->shouldNotBeCalled();
        $this->redis->hmset(RedisPrefixType::WORKERS_JOB->value.'job-1', Argument::that(static fn (array $fields): bool => WorkerJobService::STATE_LOCKED === $fields['state']))->shouldBeCalled();
        $this->redis->expire(Argument::cetera())->shouldBeCalled();
        $this->queue->publishReminder('job-1', 1)->shouldBeCalled();
        $this->redis->sadd(RedisPrefixType::WORKERS_LOCKED->value.self::WORKER_ID, ['job-1'])->shouldBeCalled();
        $channel->basic_ack(1)->shouldBeCalled();
        $channel->close()->shouldBeCalled();

        $this->assertNull($this->createService()->next($this->createWorker()));
    }

    public function testRemindersKeepWaitingWhileTheElementIsLocked(): void
    {
        $this->provideHeldBackJob();
        $this->locks->getEffectiveLocks(Argument::any())->willReturn([$this->lock()]);
        $this->queue->publishReminder('job-1', 1)->shouldBeCalled();
        $this->queue->publishJob(Argument::cetera())->shouldNotBeCalled();

        $this->createService()->handleReminder(['jobId' => 'job-1', 'attempt' => 1]);
    }

    public function testAHeldBackJobIsQueuedOnceUnlockedWithoutCountingAnAttempt(): void
    {
        $this->provideHeldBackJob();
        $this->locks->getEffectiveLocks(Argument::any())->willReturn([]);
        $this->redis->eval(Argument::cetera())->willReturn(1);
        $this->queue->publishJob(self::WORKER_ID, 'normal', Argument::that(static fn (array $message): bool => 1 === $message['attempt']))->shouldBeCalled();
        $this->redis->srem(RedisPrefixType::WORKERS_LOCKED->value.self::WORKER_ID, ['job-1'])->shouldBeCalled();

        $this->createService()->handleReminder(['jobId' => 'job-1', 'attempt' => 1]);
    }

    private function provideHeldBackJob(): void
    {
        $this->redis->hgetall(RedisPrefixType::WORKERS_JOB->value.'job-1')->willReturn([
            'state' => WorkerJobService::STATE_LOCKED,
            'worker' => self::WORKER_ID,
            'element' => self::ELEMENT_ID,
            'priority' => 'normal',
            'attempt' => '1',
            'definedAt' => (string) time(),
            'message' => '{"jobId":"job-1","attempt":1}',
        ]);
        $this->workers->find(self::WORKER_ID)->willReturn($this->createWorker());
    }
}
