<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

class GetWellKnownJwksTest extends WorkerExampleTestCase
{
    public function testGetWellKnownJwksSuccess(): void
    {
        $response = $this->runGetRequest('/.well-known/jwks.json', null);
        $this->assertRecorded($response, 'system/get-well-known-jwks', 200, true);
    }
}
