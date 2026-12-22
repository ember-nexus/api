<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PostJobDeclineTest extends WorkerExampleTestCase
{
    public function testPostJobDeclineSuccess(): void
    {
        $job = $this->prepareJob('example-post-job-decline');
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], ['reason' => 'Unsupported CAD variant']);
        $this->assertRecorded($response, 'job/post-job-decline', 204, false, self::VOLATILE);
    }

    public function testPostJobDeclineFailure401(): void
    {
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/decline', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'job/post-job-decline', 401, true);
    }

    public function testPostJobDeclineFailure403(): void
    {
        $job = $this->prepareJob('example-post-job-decline');
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/decline', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-decline', 403, true);
    }

    public function testPostJobDeclineFailure409(): void
    {
        $job = $this->prepareJob('example-post-job-decline');
        $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], []);
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-decline', 409, true, self::VOLATILE);
    }
}
