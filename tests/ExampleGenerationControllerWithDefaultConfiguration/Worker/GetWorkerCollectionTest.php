<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class GetWorkerCollectionTest extends WorkerExampleTestCase
{
    public function testGetWorkerCollectionSuccess(): void
    {
        $this->defineWorker('example-collection');
        $response = $this->runGetRequest('/worker', self::ADMIN_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker-collection', 200, true, array_merge(self::VOLATILE, ['"totalNodes"', '"self"', '"first"', '"last"', '"next"', '"previous"', '"events"', '"types"', '"rule"', '"enabled"', '"priority"', '"user"', '"description"', '"exclusiveKey"', '"postCreate"', '"ExampleDocument"']));
    }

    public function testGetWorkerCollectionFailure401(): void
    {
        $response = $this->runGetRequest('/worker', 'tokenDoesNotExist');
        $this->assertRecorded($response, 'worker/get-worker-collection', 401, true);
    }

    public function testGetWorkerCollectionFailure403(): void
    {
        $response = $this->runGetRequest('/worker', self::WRITER_TOKEN);
        $this->assertRecorded($response, 'worker/get-worker-collection', 403, true);
    }
}
