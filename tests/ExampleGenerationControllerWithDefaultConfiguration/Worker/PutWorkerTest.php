<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class PutWorkerTest extends WorkerExampleTestCase
{
    public function testPutWorkerSuccess201(): void
    {
        $this->runDeleteRequest('/worker/example-put', self::ADMIN_TOKEN);
        $response = $this->runPutRequest('/worker/example-put', self::ADMIN_TOKEN, ['name' => 'example-put', 'events' => ['create', 'update'], 'types' => ['Image*'], 'rule' => '"file" in keys(changes)', 'user' => self::RUNNER_ID]);
        $this->assertRecorded($response, 'worker/put-worker', 201);
    }

    public function testPutWorkerSuccess204(): void
    {
        $this->runPutRequest('/worker/example-put-again', self::ADMIN_TOKEN, ['name' => 'example-put-again', 'events' => ['create', 'update'], 'types' => ['Image*'], 'rule' => '"file" in keys(changes)', 'user' => self::RUNNER_ID]);
        $response = $this->runPutRequest('/worker/example-put-again', self::ADMIN_TOKEN, ['name' => 'example-put-again', 'events' => ['create', 'update'], 'types' => ['Image*'], 'rule' => '"file" in keys(changes)', 'user' => self::RUNNER_ID]);
        $this->assertRecorded($response, 'worker/put-worker', 204);
    }

    public function testPutWorkerFailure400(): void
    {
        $response = $this->runPutRequest('/worker/example-invalid', self::ADMIN_TOKEN, ['name' => 'example-invalid', 'events' => ['postSomething'], 'types' => ['*'], 'user' => self::RUNNER_ID]);
        $this->assertRecorded($response, 'worker/put-worker', 400, true);
    }

    public function testPutWorkerFailure401(): void
    {
        $response = $this->runPutRequest('/worker/example-put', 'tokenDoesNotExist', []);
        $this->assertRecorded($response, 'worker/put-worker', 401, true);
    }

    public function testPutWorkerFailure403(): void
    {
        $response = $this->runPutRequest('/worker/example-put', self::WRITER_TOKEN, []);
        $this->assertRecorded($response, 'worker/put-worker', 403, true);
    }

    public function testPutWorkerFailure409(): void
    {
        $this->defineWorker('example-taken');
        $this->runPutRequest('/worker/example-taker', self::ADMIN_TOKEN, ['name' => 'example-taker', 'events' => ['create', 'update'], 'types' => ['Image*'], 'rule' => '"file" in keys(changes)', 'user' => self::RUNNER_ID]);
        $id = json_decode((string) $this->runGetRequest('/worker/example-taker', self::ADMIN_TOKEN)->getBody(), true)['id'];
        $response = $this->runPutRequest('/worker/'.$id, self::ADMIN_TOKEN, ['name' => 'example-taken', 'events' => ['create', 'update'], 'types' => ['Image*'], 'rule' => '"file" in keys(changes)', 'user' => self::RUNNER_ID]);
        $this->assertRecorded($response, 'worker/put-worker', 409, true);
    }
}
