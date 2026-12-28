<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class GetWorkerQueueTest extends WorkerExampleTestCase
{
    public function testGetWorkerQueueSuccess(): void
    {
        $this->defineWorker('example-queue');
        $response = $this->runGetRequest('/worker/example-queue/queue', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker-queue', 200, true, self::VOLATILE);
    }

    public function testGetWorkerQueueFailure401(): void
    {
        $response = $this->runGetRequest('/worker/example-queue/queue', 'tokenDoesNotExist');
        $this->assertRecorded($response, 'worker/get-worker-queue', 401, true);
    }

    public function testGetWorkerQueueFailure403(): void
    {
        $response = $this->runGetRequest('/worker/example-queue/queue', self::WRITER_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker-queue', 403, true);
    }

    public function testGetWorkerQueueFailure404(): void
    {
        $response = $this->runGetRequest('/worker/example-does-not-exist/queue', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker-queue', 404, true);
    }
}
