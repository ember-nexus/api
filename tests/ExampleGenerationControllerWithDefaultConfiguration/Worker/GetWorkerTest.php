<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class GetWorkerTest extends WorkerExampleTestCase
{
    public function testGetWorkerSuccess(): void
    {
        $this->defineWorker('example-get');
        $response = $this->runGetRequest('/worker/example-get', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker', 200, true, self::VOLATILE);
    }

    public function testGetWorkerFailure401(): void
    {
        $response = $this->runGetRequest('/worker/example-get', 'tokenDoesNotExist');
        $this->assertRecorded($response, 'worker/get-worker', 401, true);
    }

    public function testGetWorkerFailure403(): void
    {
        $response = $this->runGetRequest('/worker/example-get', self::WRITER_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker', 403, true);
    }

    public function testGetWorkerFailure404(): void
    {
        $response = $this->runGetRequest('/worker/example-does-not-exist', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker', 404, true);
    }
}
