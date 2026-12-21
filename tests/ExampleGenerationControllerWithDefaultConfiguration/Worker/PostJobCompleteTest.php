<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PostJobCompleteTest extends WorkerExampleTestCase
{
    public function testPostJobCompleteSuccess(): void
    {
        $job = $this->prepareJob('example-post-job-complete');
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/complete', $job['token']);
        $this->assertRecorded($response, 'job/post-job-complete', 204, false, self::VOLATILE);
    }

    public function testPostJobCompleteFailure401(): void
    {
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/complete', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'job/post-job-complete', 401, true);
    }

    public function testPostJobCompleteFailure403(): void
    {
        $job = $this->prepareJob('example-post-job-complete');
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/complete', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-complete', 403, true);
    }

    public function testPostJobCompleteFailure409(): void
    {
        $job = $this->prepareJob('example-post-job-complete');
        $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], []);
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/complete', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-complete', 409, true, self::VOLATILE);
    }
}
