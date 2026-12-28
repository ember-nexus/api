<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server503ServiceUnavailableExceptionFactory;
use App\Service\ElementManager;
use App\Service\ElementToRawService;
use App\Service\Jwt\JwtService;
use App\Service\Lock\ElementLockService;
use App\Service\Rendition\RenditionService;
use App\Type\RedisPrefixType;
use App\Type\Uuid;
use App\Type\Worker\JobScope;
use App\Type\Worker\WorkerDefinition;
use App\Type\Worker\WorkerQueueMessage;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\WorkersConfiguration;
use Monolog\Attribute\WithMonologChannel;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Throwable;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\strtotime;

/**
 * The life of a job after it was enqueued: handing it out (`next`), heartbeats, the outcome reported by the worker
 * (`complete`, `fail`, `decline`) and the follow up of timeouts, retries and dead letters. Jobs of locked elements are
 * held back until the lock is gone. The state of a job is the
 * Redis hash `workers:job:{jobId}`; every transition is a compare-and-set on state and attempt, so concurrent requests
 * and reminders can not both win. Losing the state of a job leads to duplicate execution, never to a lost job.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[WithMonologChannel('worker')]
class WorkerJobService
{
    public const string STATE_QUEUED = 'queued';
    public const string STATE_STARTED = 'started';
    public const string STATE_DONE = 'done';
    public const string STATE_RETRYING = 'retrying';
    public const string STATE_DECLINED = 'declined';
    public const string STATE_DEAD = 'dead';
    /** not handed out yet, as the element is locked */
    public const string STATE_LOCKED = 'locked';
    public const int STATE_MARGIN_IN_SECONDS = 86400;
    /** how often a job may fail to be handed out before it becomes a dead letter */
    public const int MAX_START_ATTEMPTS = 3;

    /**
     * Sets the fields if state, attempt and (if given) deadline are as expected: KEYS[1] the job, ARGV[1] state,
     * ARGV[2] attempt, ARGV[3] deadline or empty, then pairs of field and value.
     */
    private const string COMPARE_AND_SET = <<<'LUA'
        if redis.call('HGET', KEYS[1], 'state') ~= ARGV[1] then return 0 end
        if redis.call('HGET', KEYS[1], 'attempt') ~= ARGV[2] then return 0 end
        if ARGV[3] ~= '' and redis.call('HGET', KEYS[1], 'deadline') ~= ARGV[3] then return 0 end
        for i = 4, #ARGV, 2 do redis.call('HSET', KEYS[1], ARGV[i], ARGV[i + 1]) end
        return 1
        LUA;

    private const string DELETE_IF_EQUAL = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end
        return 0
        LUA;

    public function __construct(
        private RedisClient $redisClient,
        private WorkerQueueService $workerQueueService,
        private WorkerEngineService $workerEngineService,
        private WorkerJobEnqueueService $workerJobEnqueueService,
        private WorkerMetricsService $workerMetricsService,
        private WorkerService $workerService,
        private ElementManager $elementManager,
        private ElementToRawService $elementToRawService,
        private ElementLockService $elementLockService,
        private RenditionService $renditionService,
        private JwtService $jwtService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private LoggerInterface $logger,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Server503ServiceUnavailableExceptionFactory $server503ServiceUnavailableExceptionFactory,
    ) {
    }

    /**
     * Hands out the next job of the worker.
     *
     * @return array<string, mixed>|null the job, null if there is none
     */
    public function next(WorkerDefinition $worker): ?array
    {
        $workerId = $worker->id->toString();
        $config = $this->emberNexusConfiguration->getWorkers();
        if (!$worker->isActive() || null === $worker->userId) {
            return null;
        }
        // without a token no job can be handed out, so no message is touched
        if (!$this->jwtService->canSign()) {
            $this->logger->error('Jobs can not be handed out, job tokens can not be signed: check jwt.signingKid, the key folder and the kill switches.');
            throw $this->server503ServiceUnavailableExceptionFactory->createFromTemplate('signing of job tokens');
        }
        $nonEmpty = array_keys(array_filter($this->workerQueueService->countJobs($workerId), static fn (int $count): bool => $count > 0));
        $job = null;
        while (null === $job) {
            $priority = $this->workerEngineService->pickPriority($workerId, WorkersConfiguration::PRIORITIES, $config->priorityWeights, $nonEmpty);
            if (null === $priority) {
                break;
            }
            $message = $this->workerQueueService->get(WorkerQueueService::getJobQueueName($workerId, $priority));
            if (null === $message) {
                $nonEmpty = array_values(array_diff($nonEmpty, [$priority]));
                continue;
            }
            try {
                $job = $this->start($worker, $message, $priority);
            } catch (Throwable $throwable) {
                $this->handleFailedStart($workerId, $priority, $message, $throwable);
                throw $throwable;
            }
        }

        return $job;
    }

    /**
     * @return array<string, mixed>
     */
    public function heartbeat(JobScope $scope): array
    {
        $job = $this->getStartedJob($scope);
        $config = $this->emberNexusConfiguration->getWorkers();
        $now = time();
        $deadline = (int) ($job['deadline'] ?? 0);
        $newDeadline = max($deadline, min($now + $config->tokenTtlInSeconds, (int) ($job['startedAt'] ?? $now) + $config->maxJobDurationInSeconds));
        if (!$this->compareAndSet($scope->jobId, self::STATE_STARTED, $scope->attempt, ['deadline' => (string) $newDeadline], $job['deadline'] ?? '')) {
            throw $this->conflict($scope);
        }

        return [
            'type' => '_HeartbeatResponse',
            'expiresAt' => self::formatTime($newDeadline),
            'token' => $this->signJobToken($scope->userId, $scope->workerId, $scope->jobId, $scope->attempt, $scope->elementIds, $newDeadline, $scope->kids),
        ];
    }

    /**
     * Whether a job which was started for the element is not finished yet, including its retries, and works on the
     * current file. Its pending key is gone, so that another request would create a second one.
     */
    public function hasUnfinishedJob(string $workerId, NodeElementInterface|RelationElementInterface $element): bool
    {
        $jobId = $this->redisClient->get(RedisPrefixType::WORKERS_STARTED_JOB->value.$workerId.':'.(string) $element->getId()?->toString());
        if (null === $jobId) {
            return false;
        }
        /** @psalm-suppress MixedAssignment */
        [$state, $sourceHash] = $this->redisClient->hmget(RedisPrefixType::WORKERS_JOB->value.$jobId, ['state', 'sourceHash']);

        return in_array($state, [self::STATE_STARTED, self::STATE_RETRYING, self::STATE_QUEUED, self::STATE_LOCKED], true)
            && $sourceHash === ($this->renditionService->getSourceHash($element) ?? '');
    }

    /**
     * Hash of the file of the element when the job was handed out, empty if it had none, null if the job is unknown.
     */
    public function getSourceHash(string $jobId): ?string
    {
        return $this->redisClient->hget(RedisPrefixType::WORKERS_JOB->value.$jobId, 'sourceHash');
    }

    public function complete(JobScope $scope): void
    {
        $this->getStartedJob($scope);
        if (!$this->compareAndSet($scope->jobId, self::STATE_STARTED, $scope->attempt, ['state' => self::STATE_DONE])) {
            throw $this->conflict($scope);
        }
        $this->redisClient->srem(RedisPrefixType::WORKERS_INPROGRESS->value.$scope->workerId, [$scope->jobId]);
        $this->workerMetricsService->record($scope->workerId, WorkerMetricsService::COMPLETED);
    }

    /**
     * @return array<string, mixed> the response of `fail`
     */
    public function fail(JobScope $scope, bool $retryable, ?string $title, ?string $detail): array
    {
        $job = $this->getStartedJob($scope);
        $this->logger->notice('A worker reported a failed job.', ['job' => $scope->jobId, 'worker' => $scope->workerId, 'attempt' => $scope->attempt, 'retryable' => $retryable, 'title' => $title, 'detail' => $detail]);

        return $this->failJob($scope->jobId, $job, $retryable, null);
    }

    public function decline(JobScope $scope, ?string $reason): void
    {
        $job = $this->getStartedJob($scope);
        $this->logger->info('A worker declined a job.', ['job' => $scope->jobId, 'worker' => $scope->workerId, 'reason' => $reason]);
        if (!$this->compareAndSet($scope->jobId, self::STATE_STARTED, $scope->attempt, ['state' => self::STATE_DECLINED])) {
            throw $this->conflict($scope);
        }
        $moved = $this->orRestoreStarted($scope->jobId, fn (): bool => $this->moveToCandidate($job));
        $this->redisClient->srem(RedisPrefixType::WORKERS_INPROGRESS->value.$scope->workerId, [$scope->jobId]);
        $this->workerMetricsService->record($scope->workerId, WorkerMetricsService::DECLINED);
        if (!$moved) {
            $this->logger->warning('A job was declined and no other worker is available for it, it ends here.', ['job' => $scope->jobId, 'worker' => $scope->workerId, 'element' => $job['element'] ?? null]);
        }
    }

    /**
     * Handles a reminder `{jobId, attempt}` which came back from the queue of expired reminders.
     *
     * @param array<string, mixed> $reminder
     */
    public function handleReminder(array $reminder): void
    {
        $jobId = $reminder['jobId'] ?? null;
        $attempt = $reminder['attempt'] ?? null;
        if (!is_string($jobId) || !is_int($attempt)) {
            return;
        }
        $job = $this->loadJob($jobId);
        if ([] === $job || (int) ($job['attempt'] ?? 0) !== $attempt) {
            return; // gone, or a newer attempt has its own reminders
        }
        if (null === $this->workerService->find($job['worker'] ?? '')) {
            // the queues of the worker are gone with it, publishing to them would create them again
            $this->redisClient->del(RedisPrefixType::WORKERS_JOB->value.$jobId);

            return;
        }
        $now = time();
        switch ($job['state'] ?? '') {
            case self::STATE_STARTED:
                if ((int) ($job['deadline'] ?? 0) > $now) {
                    $this->workerQueueService->publishReminder($jobId, $attempt);

                    return;
                }
                $this->logger->notice('A job ran into its deadline.', ['job' => $jobId, 'worker' => $job['worker'] ?? '', 'attempt' => $attempt]);
                $this->failJob($jobId, $job, true, $job['deadline'] ?? '', WorkerMetricsService::EXPIRED);
                break;
            case self::STATE_RETRYING:
                if ((int) ($job['retryAt'] ?? 0) > $now) {
                    $this->workerQueueService->publishReminder($jobId, $attempt);

                    return;
                }
                $this->requeue($jobId, $job);
                break;
            case self::STATE_LOCKED:
                // an expired job is queued as well, handing it out drops it
                $isExpired = (int) ($job['definedAt'] ?? 0) + $this->emberNexusConfiguration->getWorkers()->startWindowInSeconds < $now;
                if (!$isExpired && $this->isLocked($job['element'] ?? '')) {
                    $this->workerQueueService->publishReminder($jobId, $attempt);

                    return;
                }
                $this->requeue($jobId, $job, self::STATE_LOCKED);
                break;
            default:
                break; // done, declined, dead, queued
        }
    }

    /**
     * Replays the dead letters of the worker which are due; the others go to the end of the queue.
     *
     * @return int the number of replayed jobs
     */
    public function replayDeadLetters(string $workerId): int
    {
        $queue = WorkerQueueService::getDeadQueueName($workerId);
        $delays = $this->emberNexusConfiguration->getWorkers()->deadLetterReplayInSeconds;
        $replayed = 0;
        for ($remaining = $this->workerQueueService->count($queue); $remaining > 0; --$remaining) {
            $message = $this->workerQueueService->get($queue);
            if (null === $message) {
                break;
            }
            $replayed += $this->replayDeadLetter($workerId, $message, $delays) ? 1 : 0;
        }

        return $replayed;
    }

    /**
     * @param list<int> $delays
     */
    private function replayDeadLetter(string $workerId, WorkerQueueMessage $message, array $delays): bool
    {
        $data = $message->data;
        $replays = is_int($data['replays'] ?? null) ? $data['replays'] : 0;
        $deadAt = is_int($data['deadAt'] ?? null) ? $data['deadAt'] : 0;
        if ($replays >= count($delays)) {
            $this->logger->error('A dead letter was replayed as often as configured and is dropped.', ['worker' => $workerId, 'job' => $data['jobId'] ?? null, 'element' => $data['elementId'] ?? null]);
            $message->ack();

            return false;
        }
        if ($deadAt + $delays[$replays] > time()) {
            $this->workerQueueService->publishDead($workerId, $data); // to the end of the queue
            $message->ack();

            return false;
        }
        $priority = is_string($data['priority'] ?? null) ? $data['priority'] : WorkersConfiguration::PRIORITY_NORMAL;
        unset($data['deadAt']);
        unset($data['startFailures']);
        $data['replays'] = $replays + 1;
        $data['attempt'] = 1;
        $this->workerQueueService->publishJob($workerId, $priority, $data);
        $message->ack();

        return true;
    }

    /**
     * A job which could not be handed out goes to the end of its queue, so that it does not block the others. After
     * {@see self::MAX_START_ATTEMPTS} attempts it becomes a dead letter, which is replayed later and finally dropped.
     */
    private function handleFailedStart(string $workerId, string $priority, WorkerQueueMessage $message, Throwable $throwable): void
    {
        $data = $message->data;
        $failures = (is_int($data['startFailures'] ?? null) ? $data['startFailures'] : 0) + 1;
        $data['startFailures'] = $failures;
        $context = ['worker' => $workerId, 'job' => $data['jobId'] ?? null, 'element' => $data['elementId'] ?? null, 'failures' => $failures, 'exception' => $throwable->getMessage()];
        try {
            if ($failures < self::MAX_START_ATTEMPTS) {
                $this->logger->warning('A job could not be handed out, it is tried again.', $context);
                $this->workerQueueService->publishJob($workerId, $priority, $data);
            } else {
                $this->logger->error('A job could not be handed out repeatedly and becomes a dead letter.', $context);
                $data['deadAt'] = time();
                $data['replays'] = is_int($data['replays'] ?? null) ? $data['replays'] : 0;
                $this->workerQueueService->publishDead($workerId, $data);
                $this->workerMetricsService->record($workerId, WorkerMetricsService::DEAD);
            }
            $message->ack();
        } catch (Throwable $publishFailure) {
            $this->logger->error('A job which could not be handed out stays in its queue.', [...$context, 'publishException' => $publishFailure->getMessage()]);
            $message->requeue();
        }
    }

    /**
     * @return array<string, mixed>|null the job, null if it was dropped
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function start(WorkerDefinition $worker, WorkerQueueMessage $message, string $priority): ?array
    {
        $data = $message->data;
        $config = $this->emberNexusConfiguration->getWorkers();
        $jobId = $data['jobId'] ?? null;
        $elementId = $data['elementId'] ?? null;
        $elementType = $data['elementType'] ?? null;
        $event = $data['event'] ?? null;
        $definedAt = is_string($data['definedAt'] ?? null) ? self::parseTime($data['definedAt']) : 0;
        if (!is_string($jobId) || !is_string($elementId) || !Uuid::isValid($elementId) || !is_string($elementType) || !is_array($event) || !is_string($event['type'] ?? null)) {
            $this->logger->error('A job message is invalid and is dropped.', ['worker' => $worker->id->toString()]);
            $message->ack();

            return null;
        }
        $workerId = $worker->id->toString();
        $eventType = $event['type'];
        $isExpired = $definedAt + $config->startWindowInSeconds < time();
        // the pending key stays, so that further changes are merged into the job which waits
        if (!$isExpired && WorkerDefinition::EVENT_DELETE !== $eventType && $this->isLocked($elementId)) {
            $this->holdBack($workerId, $jobId, $elementId, $priority, $definedAt, $data);
            $message->ack();

            return null;
        }
        // before the element is read: a write from now on creates a new job instead of being merged into this one
        $this->redisClient->eval(self::DELETE_IF_EQUAL, 1, WorkerJobEnqueueService::getPendingKey($workerId, $elementId, $eventType), $jobId);
        if ($isExpired) {
            $this->logger->notice('A job was not started in time and is dropped.', ['job' => $jobId, 'worker' => $workerId, 'element' => $elementId]);
            $this->workerMetricsService->record($workerId, WorkerMetricsService::DROPPED);
            $message->ack();

            return null;
        }
        $element = null;
        if (WorkerDefinition::EVENT_DELETE !== $eventType) {
            $element = $this->elementManager->getElement(Uuid::fromString($elementId));
            if (null === $element) {
                $this->logger->info('A job is obsolete, its element does not exist anymore.', ['job' => $jobId, 'worker' => $workerId, 'element' => $elementId]);
                $this->workerMetricsService->record($workerId, WorkerMetricsService::DROPPED);
                $message->ack();

                return null;
            }
        }
        unset($data['startFailures']);
        $attempt = is_int($data['attempt'] ?? null) ? $data['attempt'] : 1;
        $now = time();
        $deadline = $now + $config->tokenTtlInSeconds;
        $userId = $worker->userId;
        if (null === $userId) {
            return null;
        }
        $token = $this->signJobToken($userId, $workerId, $jobId, $attempt, [$elementId], $deadline);
        // everything which can fail is done before the job is stored and the message is acknowledged, so that `next`
        // can put the message back; afterwards a failure is left to the deadline of the job
        $payload = null === $element ? ['type' => $elementType, 'id' => $elementId] : $this->elementToRawService->elementToRaw($element);
        if ($element instanceof NodeElementInterface || null === $element) {
            unset($payload['start'], $payload['end']);
        }

        $key = RedisPrefixType::WORKERS_JOB->value.$jobId;
        $this->redisClient->hmset($key, [
            'state' => self::STATE_STARTED,
            'worker' => $workerId,
            'user' => $userId->toString(),
            'element' => $elementId,
            // of the file which the worker gets to see, for the renditions which it writes
            'sourceHash' => null === $element ? '' : ($this->renditionService->getSourceHash($element) ?? ''),
            'elementType' => $elementType,
            'priority' => $priority,
            'candidates' => json_encode($data['candidates'] ?? []),
            'attempt' => (string) $attempt,
            'definedAt' => (string) $definedAt,
            'startedAt' => (string) $now,
            'deadline' => (string) $deadline,
            'retryAt' => '',
            'message' => json_encode($data),
        ]);
        $this->redisClient->expire($key, $config->maxJobDurationInSeconds + self::STATE_MARGIN_IN_SECONDS);
        $this->redisClient->sadd(RedisPrefixType::WORKERS_INPROGRESS->value.$workerId, [$jobId]);
        if ([] !== $worker->renditions) {
            $this->redisClient->setex(RedisPrefixType::WORKERS_STARTED_JOB->value.$workerId.':'.$elementId, $config->maxJobDurationInSeconds, $jobId);
        }
        $this->workerQueueService->publishReminder($jobId, $attempt);
        $message->ack();

        return [
            'type' => '_Job',
            'id' => $jobId,
            'worker' => $workerId,
            'attempt' => $attempt,
            'priority' => $priority,
            'definedAt' => self::formatTime($definedAt),
            'startedAt' => self::formatTime($now),
            'expiresAt' => self::formatTime($deadline),
            'event' => $event,
            'element' => $payload,
            'token' => $token,
        ];
    }

    /**
     * Routes a failed job: retry with backoff, next candidate or dead letter.
     *
     * @param array<string, string> $job
     * @param string|null           $expectedDeadline set if the failure was found by a reminder, so a heartbeat in between wins
     * @param string                $metric           counted once the job has left the state `started`, so lost races are not counted
     *
     * @return array<string, mixed>
     */
    private function failJob(string $jobId, array $job, bool $retryable, ?string $expectedDeadline, string $metric = WorkerMetricsService::FAILED): array
    {
        $config = $this->emberNexusConfiguration->getWorkers();
        $attempt = (int) ($job['attempt'] ?? 1);
        $workerId = $job['worker'] ?? '';
        if ($retryable && $attempt < $config->maxAttempts) {
            $retryAt = time() + $config->getBackoffInSecondsForAttempt($attempt + 1);
            if (!$this->compareAndSet($jobId, self::STATE_STARTED, $attempt, ['state' => self::STATE_RETRYING, 'retryAt' => (string) $retryAt], $expectedDeadline ?? '')) {
                throw $this->conflict(null);
            }
            $this->orRestoreStarted($jobId, fn () => $this->workerQueueService->publishReminder($jobId, $attempt));
            $this->workerMetricsService->record($workerId, $metric);
            $this->redisClient->srem(RedisPrefixType::WORKERS_INPROGRESS->value.$workerId, [$jobId]);

            return ['type' => '_FailResponse', 'next' => 'retry', 'attempt' => $attempt + 1, 'retryAt' => self::formatTime($retryAt)];
        }
        if (!$this->compareAndSet($jobId, self::STATE_STARTED, $attempt, ['state' => self::STATE_DEAD], $expectedDeadline ?? '')) {
            throw $this->conflict(null);
        }
        $moved = $this->orRestoreStarted($jobId, function () use ($job): bool {
            if ($this->moveToCandidate($job)) {
                return true;
            }
            $this->deadLetter($job);

            return false;
        });
        $this->workerMetricsService->record($workerId, $metric);
        $this->redisClient->srem(RedisPrefixType::WORKERS_INPROGRESS->value.$workerId, [$jobId]);
        if ($moved) {
            return ['type' => '_FailResponse', 'next' => 'candidate', 'attempt' => 1, 'retryAt' => null];
        }

        return ['type' => '_FailResponse', 'next' => 'deadLetter', 'attempt' => $attempt, 'retryAt' => null];
    }

    /**
     * Runs what has to follow a job which just left the state `started`. If that fails, e.g. because RabbitMQ is not
     * reachable, the job is `started` again: the worker can report the outcome once more, or the deadline handles it.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function orRestoreStarted(string $jobId, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $throwable) {
            $this->redisClient->hset(RedisPrefixType::WORKERS_JOB->value.$jobId, 'state', self::STATE_STARTED);
            throw $throwable;
        }
    }

    /**
     * Enqueues the job for the first candidate which is still active.
     *
     * @param array<string, string> $job
     */
    private function moveToCandidate(array $job): bool
    {
        /** @var list<string> $candidates */
        $candidates = json_decode($job['candidates'] ?? '[]', true);
        $message = json_decode($job['message'] ?? '{}', true);
        if (!is_array($message)) {
            return false;
        }
        while ([] !== $candidates) {
            $candidateId = array_shift($candidates);
            $candidate = $this->workerService->find($candidateId);
            if (null === $candidate || !$candidate->isActive()) {
                continue;
            }
            $event = is_array($message['event'] ?? null) ? $message['event'] : [];
            /** @var list<string> $changes */
            $changes = is_array($event['changes'] ?? null) ? array_values(array_filter($event['changes'], is_string(...))) : [];
            $this->workerJobEnqueueService->enqueueForWorker([
                'elementId' => $job['element'] ?? '',
                'elementType' => $job['elementType'] ?? '',
                'event' => is_string($event['type'] ?? null) ? $event['type'] : WorkerDefinition::EVENT_UPDATE,
                'changes' => $changes,
            ], $candidateId, $candidates, is_string($job['priority'] ?? null) ? $job['priority'] : WorkersConfiguration::PRIORITY_NORMAL, self::formatTime((int) ($job['definedAt'] ?? time())));

            return true;
        }

        return false;
    }

    /**
     * @param array<string, string> $job
     */
    private function deadLetter(array $job): void
    {
        $message = json_decode($job['message'] ?? '{}', true);
        if (!is_array($message)) {
            return;
        }
        $workerId = $job['worker'] ?? '';
        $this->logger->error('A job is dead, it is replayed later.', ['job' => $message['jobId'] ?? null, 'worker' => $workerId, 'element' => $job['element'] ?? null]);
        $message['deadAt'] = time();
        $message['replays'] = is_int($message['replays'] ?? null) ? $message['replays'] : 0;
        /** @var array<string, mixed> $message */
        $this->workerQueueService->publishDead($workerId, $message);
        $this->workerMetricsService->record($workerId, WorkerMetricsService::DEAD);
    }

    /**
     * @param array<string, string> $job
     */
    private function requeue(string $jobId, array $job, string $state = self::STATE_RETRYING): void
    {
        $attempt = (int) ($job['attempt'] ?? 1);
        $workerId = $job['worker'] ?? '';
        $message = json_decode($job['message'] ?? '{}', true);
        if (!is_array($message)) {
            return;
        }
        // waiting for a lock is no attempt
        $nextAttempt = self::STATE_RETRYING === $state ? $attempt + 1 : $attempt;
        if (!$this->compareAndSet($jobId, $state, $attempt, ['state' => self::STATE_QUEUED, 'attempt' => (string) $nextAttempt])) {
            return;
        }
        $message['attempt'] = $nextAttempt;
        try {
            /** @var array<string, mixed> $message */
            $this->workerQueueService->publishJob($workerId, is_string($job['priority'] ?? null) ? $job['priority'] : WorkersConfiguration::PRIORITY_NORMAL, $message);
        } catch (Throwable $throwable) {
            $this->redisClient->hmset(RedisPrefixType::WORKERS_JOB->value.$jobId, ['state' => $state, 'attempt' => (string) $attempt]);
            throw $throwable;
        }
        if (self::STATE_LOCKED === $state) {
            $this->redisClient->srem(RedisPrefixType::WORKERS_LOCKED->value.$workerId, [$jobId]);
        }
    }

    private function isLocked(string $elementId): bool
    {
        return Uuid::isValid($elementId) && [] !== $this->elementLockService->getEffectiveLocks(Uuid::fromString($elementId));
    }

    /**
     * Keeps a job of a locked element out of the queue; the reminders check whether the lock is gone, which covers
     * `UNLOCK` and expiry alike.
     *
     * @param array<string, mixed> $message
     */
    private function holdBack(string $workerId, string $jobId, string $elementId, string $priority, int $definedAt, array $message): void
    {
        $attempt = is_int($message['attempt'] ?? null) ? $message['attempt'] : 1;
        $key = RedisPrefixType::WORKERS_JOB->value.$jobId;
        $this->redisClient->hmset($key, [
            'state' => self::STATE_LOCKED,
            'worker' => $workerId,
            'element' => $elementId,
            'priority' => $priority,
            'attempt' => (string) $attempt,
            'definedAt' => (string) $definedAt,
            'message' => json_encode($message),
        ]);
        $this->redisClient->expire($key, $this->emberNexusConfiguration->getWorkers()->startWindowInSeconds + self::STATE_MARGIN_IN_SECONDS);
        $this->redisClient->sadd(RedisPrefixType::WORKERS_LOCKED->value.$workerId, [$jobId]);
        $this->workerQueueService->publishReminder($jobId, $attempt);
        $this->logger->debug('A job waits until its element is unlocked.', ['job' => $jobId, 'worker' => $workerId, 'element' => $elementId]);
    }

    /**
     * @return array<string, string>
     */
    private function getStartedJob(JobScope $scope): array
    {
        $job = $this->loadJob($scope->jobId);
        if ([] === $job || self::STATE_STARTED !== ($job['state'] ?? null) || (int) ($job['attempt'] ?? 0) !== $scope->attempt || ($job['worker'] ?? null) !== $scope->workerId) {
            throw $this->conflict($scope);
        }

        return $job;
    }

    /**
     * @return array<string, string>
     */
    private function loadJob(string $jobId): array
    {
        /** @var array<string, string> $job */
        $job = $this->redisClient->hgetall(RedisPrefixType::WORKERS_JOB->value.$jobId);

        return $job;
    }

    /**
     * @param array<string, string> $set
     */
    private function compareAndSet(string $jobId, string $state, int $attempt, array $set, string $deadline = ''): bool
    {
        $arguments = [$state, (string) $attempt, $deadline];
        foreach ($set as $field => $value) {
            $arguments[] = $field;
            $arguments[] = $value;
        }

        return 1 === $this->redisClient->eval(self::COMPARE_AND_SET, 1, RedisPrefixType::WORKERS_JOB->value.$jobId, ...$arguments);
    }

    /**
     * @param list<string> $elementIds
     * @param list<string> $kids       the keys which signed the tokens this one is issued for
     */
    private function signJobToken(Uuid $userId, string $workerId, string $jobId, int $attempt, array $elementIds, int $expires, array $kids = []): string
    {
        return $this->jwtService->sign([
            'sub' => $userId->toString(),
            'worker' => $workerId,
            'job' => $jobId,
            'attempt' => $attempt,
            'scope' => ['elements' => $elementIds],
            ...([] === $kids ? [] : ['kids' => $kids]),
        ], $expires);
    }

    private function conflict(?JobScope $scope): Client409ConflictException
    {
        return $this->client409ConflictExceptionFactory->createFromDetail(null === $scope
            ? 'The job changed in the meantime.'
            : sprintf("The job '%s' is not in progress in attempt %d.", $scope->jobId, $scope->attempt));
    }

    public function assertJobScope(?JobScope $scope, string $jobId): JobScope
    {
        if (null === $scope || $scope->jobId !== $jobId) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('This endpoint needs the token of the job.');
        }

        return $scope;
    }

    public static function parseTime(string $time): int
    {
        try {
            return strtotime($time);
        } catch (Throwable) {
            return 0;
        }
    }

    public static function formatTime(int $time): string
    {
        return gmdate(DATE_ATOM, $time);
    }
}
