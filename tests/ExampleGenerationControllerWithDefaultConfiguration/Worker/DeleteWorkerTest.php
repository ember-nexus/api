<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class DeleteWorkerTest extends WorkerExampleTestCase
{
    public function testDeleteWorkerSuccess(): void
    {
        $this->defineWorker('example-delete');
        $response = $this->runDeleteRequest('/worker/example-delete', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/delete-worker', 204);
    }

    public function testDeleteWorkerFailure401(): void
    {
        $response = $this->runDeleteRequest('/worker/example-delete', 'tokenDoesNotExist');
        $this->assertRecorded($response, 'worker/delete-worker', 401, true);
    }

    public function testDeleteWorkerFailure403(): void
    {
        $response = $this->runDeleteRequest('/worker/example-delete', self::WRITER_TOKEN);
        $this->assertRecorded($response, 'worker/delete-worker', 403, true);
    }

    public function testDeleteWorkerFailure404(): void
    {
        $response = $this->runDeleteRequest('/worker/example-does-not-exist', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/delete-worker', 404, true);
    }
}
