<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * The life of jobs: event, `next`, work with the job token, outcome.
 */
class WorkerJobCycleTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    public function testFullCycleFromEventToCompletion(): void
    {
        $name = $this->uniqueName('cycle');
        $type = $this->uniqueType('Cycle');
        $workerId = $this->defineWorker($name, $type, ['priority' => 1]);
        $this->assertNull($this->next($name), 'Without events there are no jobs.');

        $elementId = $this->createTyped($type, ['title' => 'first']);
        $job = $this->waitForJob($name);

        $this->assertSame('_Job', $job['type']);
        $this->assertSame($workerId, $job['worker']);
        $this->assertSame(1, $job['attempt']);
        $this->assertSame('normal', $job['priority']);
        $this->assertSame('create', $job['event']['type']);
        $this->assertContains('title', $job['event']['changes']);
        $this->assertSame($type, $job['element']['type']);
        $this->assertSame($elementId, $job['element']['id']);
        $this->assertSame('first', $job['element']['data']['title']);
        $this->assertGreaterThan(strtotime($job['startedAt']), strtotime($job['expiresAt']));
        $claims = $this->claimsOf($job['token']);
        $this->assertSame(self::RUNNER_ID, $claims['sub']);
        $this->assertSame($workerId, $claims['worker']);
        $this->assertSame($job['id'], $claims['job']);
        $this->assertSame(1, $claims['attempt']);
        $this->assertSame(['elements' => [$elementId]], $claims['scope']);

        $this->assertNull($this->next($name), 'The job is handed out once.');

        // the worker user has no access to the element, the job token adds it
        $this->assertIsProblemResponse($this->runGetRequest('/'.$elementId, self::RUNNER_TOKEN), 404);
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $job['token'])->getStatusCode());
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId.'/related', $job['token'])->getStatusCode());
        $this->assertNoContentResponse($this->runWithJwt('PATCH', '/'.$elementId, $job['token'], ['result' => 'done']));
        $this->assertSame('done', $this->getBody($this->runGetRequest('/'.$elementId, self::WRITER_TOKEN))['data']['result']);
        // elements out of scope stay as protected as for the user
        $other = $this->createTyped($this->uniqueType('Other'));
        $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$other, $job['token']), 404);
        $this->assertIsProblemResponse($this->runWithJwt('PATCH', '/'.$other, $job['token'], ['result' => 'no']), 404);

        $heartbeat = $this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $job['token']);
        $this->assertSame(200, $heartbeat->getStatusCode());
        $body = $this->getBody($heartbeat);
        $this->assertSame('_HeartbeatResponse', $body['type']);
        $this->assertSame($job['id'], $this->claimsOf($body['token'])['job']);
        $this->assertGreaterThanOrEqual(strtotime($job['expiresAt']), strtotime($body['expiresAt']));

        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']));
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']), 409);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $job['token']), 409);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/fail', $job['token'], ['retryable' => true]), 409);
        $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $job['token']), 401);
    }

    public function testOnlyTheUserOfTheWorkerGetsItsJobs(): void
    {
        $name = $this->uniqueName('owner');
        $type = $this->uniqueType('Owner');
        $this->defineWorker($name, $type);
        $this->createTyped($type);

        foreach ([self::OUTSIDER_TOKEN, self::RUNNER_TWO_TOKEN, self::WRITER_TOKEN, self::ADMIN_TOKEN] as $token) {
            $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$name.'/next', $token, []), 403);
        }
        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$name.'/next', null, []), 403);
        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$this->uniqueName('missing').'/next', self::RUNNER_TOKEN, []), 404);
        $this->assertNotNull($this->waitForJob($name));
    }

    public function testJobTokensOfOtherJobsAreRejected(): void
    {
        $nameA = $this->uniqueName('tokena');
        $nameB = $this->uniqueName('tokenb');
        $type = $this->uniqueType('Tokens');
        $this->defineWorker($nameA, $type);
        $this->defineWorker($nameB, $type);
        $this->createTyped($type);
        $jobA = $this->waitForJob($nameA);
        $jobB = $this->waitForJob($nameB);

        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$jobB['id'].'/complete', $jobA['token']), 403);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$jobA['id'].'/complete', self::RUNNER_TOKEN), 403);
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$jobA['id'].'/complete', $jobA['token']));
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$jobB['id'].'/complete', $jobB['token']));
    }

    public function testChangesBeforeTheJobStartsAreMerged(): void
    {
        $name = $this->uniqueName('merge');
        $type = $this->uniqueType('Merge');
        $this->defineWorker($name, $type);
        $elementId = $this->createTyped($type, ['title' => 'v1']);
        $this->assertNoContentResponse($this->runPatchRequest('/'.$elementId, self::WRITER_TOKEN, ['title' => 'v2']));
        $this->assertNoContentResponse($this->runPatchRequest('/'.$elementId, self::WRITER_TOKEN, ['title' => 'v3']));

        $job = $this->waitForJob($name);

        $this->assertSame('v3', $job['element']['data']['title'], 'The worker sees the latest state.');
        $this->assertNull($this->next($name), 'There is one job for the three events.');

        // after the job started, the next change is a new job
        $this->assertNoContentResponse($this->runPatchRequest('/'.$elementId, self::WRITER_TOKEN, ['title' => 'v4']));
        $second = $this->waitForJob($name);
        $this->assertNotSame($job['id'], $second['id']);
        $this->assertSame('update', $second['event']['type']);
    }

    public function testRemovingTheFileOfAnElementIsAnUpdate(): void
    {
        $name = $this->uniqueName('filegone');
        $type = $this->uniqueType('FileGone');
        $this->defineWorker($name, $type, ['events' => ['update'], 'rule' => '"file" in keys(changes) && file == nil']);
        $elementId = $this->createTyped($type);
        $upload = $this->sendFile(self::WRITER_TOKEN, 'PUT', $elementId, 'some words');
        $this->assertContains($upload->getStatusCode(), [201, 204], (string) $upload->getBody());
        $this->assertNoContentResponse($this->runDeleteRequest('/'.$elementId.'/file', self::WRITER_TOKEN));

        $job = $this->waitForJob($name);

        $this->assertSame($elementId, $job['element']['id']);
        $this->assertContains('file', $job['event']['changes']);
    }

    public function testDeletionsAreNotLostInWaitingJobs(): void
    {
        $name = $this->uniqueName('deleted');
        $type = $this->uniqueType('Deleted');
        $this->defineWorker($name, $type, ['events' => ['create', 'delete']]);
        $elementId = $this->createTyped($type);
        $this->assertNoContentResponse($this->runDeleteRequest('/'.$elementId, self::WRITER_TOKEN));

        // the job of the creation is obsolete and dropped, the one of the deletion is handed out
        $job = $this->waitForJob($name);

        $this->assertSame('delete', $job['event']['type']);
        $this->assertSame($elementId, $job['element']['id']);
        $this->assertNull($this->next($name));
    }

    public function testEventsTypesAndRulesDecideWhichWorkerGetsAJob(): void
    {
        $prefix = $this->uniqueType('Match');
        $events = $this->uniqueName('events');
        $wildcard = $this->uniqueName('wild');
        $rule = $this->uniqueName('rule');
        $deleted = $this->uniqueName('deleted');
        $this->defineWorker($events, $prefix.'A', ['events' => ['update']]);
        $this->defineWorker($wildcard, $prefix.'*', ['events' => ['create']]);
        $this->defineWorker($rule, $prefix.'A', ['events' => ['create', 'update'], 'rule' => 'document.size > 10 && event.type == "create" && operation == "create"']);
        $this->defineWorker($deleted, $prefix.'*', ['events' => ['delete']]);

        $small = $this->createTyped($prefix.'A', ['size' => 5]);
        $big = $this->createTyped($prefix.'B', ['size' => 50]);
        $bigA = $this->createTyped($prefix.'A', ['size' => 50]);

        // wildcard: both types, create
        $ids = [];
        for ($i = 0; $i < 3; ++$i) {
            $ids[] = $this->waitForJob($wildcard)['element']['id'];
        }
        sort($ids);
        $expected = [$small, $big, $bigA];
        sort($expected);
        $this->assertSame($expected, $ids);
        // rule: only the big element of type A
        $this->assertSame($bigA, $this->waitForJob($rule)['element']['id']);
        $this->assertNull($this->next($rule));
        // update only
        $this->assertNull($this->next($events));
        $this->assertNoContentResponse($this->runPatchRequest('/'.$small, self::WRITER_TOKEN, ['size' => 6]));
        $this->assertSame($small, $this->waitForJob($events)['element']['id']);
        // the worker for postDelete gets the id, the type and the changes only
        $this->assertNoContentResponse($this->runDeleteRequest('/'.$big, self::WRITER_TOKEN));
        $job = $this->waitForJob($deleted);
        $this->assertSame('delete', $job['event']['type']);
        $this->assertSame(['type' => $prefix.'B', 'id' => $big], $job['element']);
        // the elements of other types never reached any worker
        $this->assertNull($this->next($deleted));
    }

    public function testDisabledWorkersAndWorkersWithoutUserGetNoJobs(): void
    {
        $type = $this->uniqueType('Disabled');
        $disabled = $this->uniqueName('disabled');
        $noUser = $this->uniqueName('nouser');
        $this->defineWorker($disabled, $type, ['enabled' => false]);
        $this->defineWorker($noUser, $type, ['user' => null]);
        $this->createTyped($type);

        $this->runWorkerCron();
        $this->assertNull($this->next($disabled));
        // a worker without user can not be asked, it has nobody to run as
        $this->assertNull($this->getBody($this->runGetRequest('/worker/'.$noUser, self::ADMIN_TOKEN))['data']['user']);
        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$noUser.'/next', self::RUNNER_TOKEN, []), 403);

        // enabling gives it jobs for new events only
        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$disabled, self::ADMIN_TOKEN, ['enabled' => true]));
        $this->assertNull($this->next($disabled));
        $this->createTyped($type);
        $this->assertNotNull($this->waitForJob($disabled));
    }

    public function testChangesToWorkersTakeEffectImmediately(): void
    {
        $name = $this->uniqueName('changes');
        $type = $this->uniqueType('Changes');
        $this->defineWorker($name, $type, ['rule' => 'false']);
        $this->createTyped($type);
        $this->runWorkerCron();
        $this->assertNull($this->next($name));

        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['rule' => null]));
        $this->createTyped($type);
        $this->assertNotNull($this->waitForJob($name));

        $this->assertNoContentResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN));
        $this->createTyped($type);
        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$name.'/next', self::RUNNER_TOKEN, []), 404);
    }

    public function testDeferredMatchingCreatesJobsInTheBackground(): void
    {
        $name = $this->uniqueName('deferred');
        $type = $this->uniqueType('Deferred');
        $this->defineWorker($name, $type);

        $response = $this->runRequest('POST', '/', self::WRITER_TOKEN, ['type' => $type, 'data' => ['name' => 'deferred']], ['Prefer' => 'workers=deferred']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertStringContainsString('workers=deferred', implode(', ', $response->getHeader('Preference-Applied')));
        $elementId = $this->getUuidFromLocation($response);

        // the matching of the elements is done by the background command
        $job = $this->waitForJob($name, runCron: true);
        $this->assertSame($elementId, $job['element']['id']);

        // writes without the preference or for types without workers never apply it
        $response = $this->runRequest('POST', '/', self::WRITER_TOKEN, ['type' => $this->uniqueType('Nothing'), 'data' => ['name' => 'x']], ['Prefer' => 'workers=deferred']);
        $this->assertSame([], $response->getHeader('Preference-Applied'));
        $response = $this->runRequest('POST', '/', self::WRITER_TOKEN, ['type' => $type, 'data' => ['name' => 'x']]);
        $this->assertSame([], $response->getHeader('Preference-Applied'));
        $this->assertNotNull($this->waitForJob($name));
    }

    public function testWorkersWhichNeedPreviousAreMatchedInTheRequestEvenWhenDeferred(): void
    {
        $name = $this->uniqueName('previous');
        $type = $this->uniqueType('Previous');
        $this->defineWorker($name, $type, ['events' => ['update'], 'rule' => 'previous.title != document.title']);
        $elementId = $this->createTyped($type, ['title' => 'a']);

        $this->assertNoContentResponse($this->runPatchRequest('/'.$elementId, self::WRITER_TOKEN, ['title' => 'b'], ['Prefer' => 'workers=deferred']));
        $job = $this->next($name);
        $this->assertNotNull($job, 'The job exists without the background command.');
        $this->assertSame('b', $job['element']['data']['title']);

        $this->assertNoContentResponse($this->runPatchRequest('/'.$elementId, self::WRITER_TOKEN, ['title' => 'b', 'note' => 'unchanged title']));
        $this->assertNull($this->next($name), 'The rule compares with the state before the write.');
    }
}
