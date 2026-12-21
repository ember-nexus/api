<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PostWorkerNextTest extends WorkerExampleTestCase
{
    public function testPostWorkerNextSuccess(): void
    {
        $response = $this->prepareJobResponse('example-next-job');
        $this->assertRecorded($response, 'worker/post-worker-next', 200, true, self::VOLATILE);
    }

    public function testPostWorkerNextSuccessWithoutJob(): void
    {
        $this->defineWorker('example-next-empty');
        $response = $this->runPostRequest('/worker/example-next-empty/next', self::RUNNER_TOKEN, []);
        $this->assertRecorded($response, 'worker/post-worker-next', 204, false);
    }

    public function testPostWorkerNextFailure401(): void
    {
        $response = $this->runPostRequest('/worker/example-next-empty/next', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'worker/post-worker-next', 401, true);
    }

    public function testPostWorkerNextFailure403(): void
    {
        $this->defineWorker('example-next-empty');
        $response = $this->runPostRequest('/worker/example-next-empty/next', self::OUTSIDER_TOKEN, []);
        $this->assertRecorded($response, 'worker/post-worker-next', 403, true);
    }

    public function testPostWorkerNextFailure404(): void
    {
        $response = $this->runPostRequest('/worker/example-does-not-exist/next', self::RUNNER_TOKEN, []);
        $this->assertRecorded($response, 'worker/post-worker-next', 404, true);
    }
}
