<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PostJobHeartbeatTest extends WorkerExampleTestCase
{
    public function testPostJobHeartbeatSuccess(): void
    {
        $job = $this->prepareJob('example-post-job-heartbeat');
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/heartbeat', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-heartbeat', 200, true, self::VOLATILE);
    }

    public function testPostJobHeartbeatFailure401(): void
    {
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/heartbeat', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'job/post-job-heartbeat', 401, true);
    }

    public function testPostJobHeartbeatFailure403(): void
    {
        $job = $this->prepareJob('example-post-job-heartbeat');
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/heartbeat', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-heartbeat', 403, true);
    }

    public function testPostJobHeartbeatFailure409(): void
    {
        $job = $this->prepareJob('example-post-job-heartbeat');
        $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], []);
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/heartbeat', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-heartbeat', 409, true, self::VOLATILE);
    }
}
