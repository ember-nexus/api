<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PatchWorkerTest extends WorkerExampleTestCase
{
    public function testPatchWorkerSuccess(): void
    {
        $this->defineWorker('example-patch');
        $response = $this->runPatchRequest('/worker/example-patch', self::ADMIN_TOKEN, ['enabled' => false]);
        $this->assertRecorded($response, 'worker/patch-worker', 204);
    }

    public function testPatchWorkerFailure400(): void
    {
        $this->defineWorker('example-patch');
        $response = $this->runPatchRequest('/worker/example-patch', self::ADMIN_TOKEN, ['priority' => 'high']);
        $this->assertRecorded($response, 'worker/patch-worker', 400, true);
    }

    public function testPatchWorkerFailure401(): void
    {
        $response = $this->runPatchRequest('/worker/example-patch', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'worker/patch-worker', 401, true);
    }

    public function testPatchWorkerFailure403(): void
    {
        $response = $this->runPatchRequest('/worker/example-patch', self::WRITER_TOKEN, []);
        $this->assertRecorded($response, 'worker/patch-worker', 403, true);
    }

    public function testPatchWorkerFailure404(): void
    {
        $response = $this->runPatchRequest('/worker/example-does-not-exist', self::ADMIN_TOKEN, ['enabled' => false]);
        $this->assertRecorded($response, 'worker/patch-worker', 404, true);
    }
}
