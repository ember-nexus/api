<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * Retries, candidates, dead letters and deadlines. The test configuration allows 3 attempts, a backoff of one second and
 * checks reminders every 2 seconds.
 */
class WorkerFailureRoutingTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    public function testRetryableFailuresAreRetriedUntilTheAttemptsAreUsedUp(): void
    {
        $name = $this->uniqueName('retry');
        $type = $this->uniqueType('Retry');
        $this->defineWorker($name, $type);
        $elementId = $this->createTyped($type);

        $job = $this->waitForJob($name);
        $this->assertSame(1, $job['attempt']);
        $fail = $this->runWithJwt('POST', '/job/'.$job['id'].'/fail', $job['token'], ['retryable' => true, 'error' => ['title' => 'Decoder crashed', 'detail' => 'out of memory']]);
        $this->assertSame(200, $fail->getStatusCode());
        $body = $this->getBody($fail);
        $this->assertSame(['type' => '_FailResponse', 'next' => 'retry', 'attempt' => 2], array_intersect_key($body, ['type' => 1, 'next' => 1, 'attempt' => 1]));
        $this->assertGreaterThan(time() - 5, strtotime($body['retryAt']));
        // the token of the failed attempt does not work anymore
        $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $job['token']), 401);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']), 409);
        $this->assertNull($this->next($name), 'The retry waits for its backoff and for the reminder.');

        $second = $this->waitForJob($name, runCron: true);
        $this->assertSame($job['id'], $second['id']);
        $this->assertSame(2, $second['attempt']);
        $this->assertSame($elementId, $second['element']['id']);
        $this->assertSame(2, $this->claimsOf($second['token'])['attempt']);
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $second['token'])->getStatusCode());

        $this->assertSame('retry', $this->getBody($this->runWithJwt('POST', '/job/'.$second['id'].'/fail', $second['token'], ['retryable' => true]))['next']);
        $third = $this->waitForJob($name, runCron: true);
        $this->assertSame(3, $third['attempt']);

        // the third attempt was the last one
        $last = $this->getBody($this->runWithJwt('POST', '/job/'.$third['id'].'/fail', $third['token'], ['retryable' => true]));
        $this->assertSame('deadLetter', $last['next']);
        $this->assertSame('dead', $this->getRedis()->hget('workers:job:'.$job['id'], 'state'));
        $this->runWorkerCron();
        $this->assertNull($this->next($name));
    }

    public function testDeadlineWhichPassedCountsAsRetryableFailure(): void
    {
        $name = $this->uniqueName('deadline');
        $type = $this->uniqueType('Deadline');
        $this->defineWorker($name, $type);
        $this->createTyped($type);
        $job = $this->waitForJob($name);

        // the worker disappeared, without a heartbeat the deadline passes
        $this->getRedis()->hset('workers:job:'.$job['id'], 'deadline', (string) (time() - 5));

        $second = $this->waitForJob($name, runCron: true);
        $this->assertSame($job['id'], $second['id']);
        $this->assertSame(2, $second['attempt']);
    }

    public function testHeartbeatsKeepJobsAliveOverTheirDeadline(): void
    {
        $name = $this->uniqueName('heartbeat');
        $type = $this->uniqueType('Heartbeat');
        $this->defineWorker($name, $type);
        $this->createTyped($type);
        $job = $this->waitForJob($name);

        $this->getRedis()->hset('workers:job:'.$job['id'], 'deadline', (string) (time() + 1));
        $heartbeat = $this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $job['token']);
        $this->assertSame(200, $heartbeat->getStatusCode());
        $this->assertGreaterThan(time() + 10, strtotime($this->getBody($heartbeat)['expiresAt']));
        $this->runWorkerCron();
        sleep(3); // the reminder comes back after the deadline of before, the new deadline keeps the job
        $this->runWorkerCron();

        $this->assertNull($this->next($name));
        $this->assertSame('started', $this->getRedis()->hget('workers:job:'.$job['id'], 'state'));
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $this->getBody($heartbeat)['token']));
    }

    public function testFailuresWhichAreNotRetryableGoToTheNextCandidate(): void
    {
        $type = $this->uniqueType('Candidate');
        $key = $this->uniqueName('key');
        $special = $this->uniqueName('special');
        $general = $this->uniqueName('general');
        $specialId = $this->defineWorker($special, $type, ['exclusiveKey' => $key, 'priority' => 10]);
        $generalId = $this->defineWorker($general, $type, ['exclusiveKey' => $key, 'priority' => 1, 'user' => self::RUNNER_TWO_ID]);
        $elementId = $this->createTyped($type);

        $job = $this->waitForJob($special);
        $this->assertNull($this->next($general, self::RUNNER_TWO_TOKEN), 'Only the specialised worker gets the job.');
        $this->assertSame($specialId, $job['worker']);

        $fail = $this->getBody($this->runWithJwt('POST', '/job/'.$job['id'].'/fail', $job['token'], ['retryable' => false, 'error' => ['title' => 'Unsupported']]));
        $this->assertSame('candidate', $fail['next']);
        $candidateJob = $this->waitForJob($general, self::RUNNER_TWO_TOKEN);
        $this->assertSame($generalId, $candidateJob['worker']);
        $this->assertSame(1, $candidateJob['attempt']);
        $this->assertSame($elementId, $candidateJob['element']['id']);
        $this->assertNotSame($job['id'], $candidateJob['id']);
        $this->assertSame(self::RUNNER_TWO_ID, $this->claimsOf($candidateJob['token'])['sub']);

        // no candidate left
        $fail = $this->getBody($this->runWithJwt('POST', '/job/'.$candidateJob['id'].'/fail', $candidateJob['token'], ['retryable' => false]));
        $this->assertSame('deadLetter', $fail['next']);
    }

    public function testDeclinedJobsGoToTheNextCandidateOrEnd(): void
    {
        $type = $this->uniqueType('Decline');
        $key = $this->uniqueName('key');
        $special = $this->uniqueName('special');
        $general = $this->uniqueName('general');
        $this->defineWorker($special, $type, ['exclusiveKey' => $key, 'priority' => 10]);
        $this->defineWorker($general, $type, ['exclusiveKey' => $key, 'priority' => 1, 'user' => self::RUNNER_TWO_ID]);
        $elementId = $this->createTyped($type);

        $job = $this->waitForJob($special);
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/decline', $job['token'], ['reason' => 'Unsupported CAD variant']));
        $this->assertSame('declined', $this->getRedis()->hget('workers:job:'.$job['id'], 'state'));

        $candidateJob = $this->waitForJob($general, self::RUNNER_TWO_TOKEN);
        $this->assertSame($elementId, $candidateJob['element']['id']);
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$candidateJob['id'].'/decline', $candidateJob['token']));
        $this->runWorkerCron();
        $this->assertNull($this->next($general, self::RUNNER_TWO_TOKEN));
        $this->assertNull($this->next($special));
    }

    public function testDisabledSpecialisedWorkersLetTheNextCandidateReceiveNewJobs(): void
    {
        $type = $this->uniqueType('Takeover');
        $key = $this->uniqueName('key');
        $special = $this->uniqueName('special');
        $general = $this->uniqueName('general');
        $this->defineWorker($special, $type, ['exclusiveKey' => $key, 'priority' => 10, 'enabled' => false]);
        $this->defineWorker($general, $type, ['exclusiveKey' => $key, 'priority' => 1, 'user' => self::RUNNER_TWO_ID]);
        $elementId = $this->createTyped($type);

        $job = $this->waitForJob($general, self::RUNNER_TWO_TOKEN);

        $this->assertSame($elementId, $job['element']['id']);
        $this->assertNull($this->next($special));
    }
}
