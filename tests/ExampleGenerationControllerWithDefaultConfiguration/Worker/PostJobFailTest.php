<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PostJobFailTest extends WorkerExampleTestCase
{
    public function testPostJobFailSuccess(): void
    {
        $job = $this->prepareJob('example-post-job-fail');
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/fail', $job['token'], ['retryable' => true, 'error' => ['title' => 'Decoder crashed', 'detail' => 'out of memory']]);
        $this->assertRecorded($response, 'job/post-job-fail', 200, true, self::VOLATILE);
    }

    public function testPostJobFailFailure401(): void
    {
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/fail', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'job/post-job-fail', 401, true);
    }

    public function testPostJobFailFailure403(): void
    {
        $job = $this->prepareJob('example-post-job-fail');
        $response = $this->runRequest('POST', '/job/02IiNr0GQHNJQGyGtCkJWmKv7gwrgTZsdHM7A/fail', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-fail', 403, true);
    }

    public function testPostJobFailFailure409(): void
    {
        $job = $this->prepareJob('example-post-job-fail');
        $this->runRequest('POST', '/job/'.$job['id'].'/decline', $job['token'], []);
        $response = $this->runRequest('POST', '/job/'.$job['id'].'/fail', $job['token'], []);
        $this->assertRecorded($response, 'job/post-job-fail', 409, true, self::VOLATILE);
    }
}
