<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Element;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class PatchElementNodeTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:PsN3SfXuql92IjEUkUYZFN';
    private const string DATA = '02IiNr0GOoKiPMMnrypia7C0UK8m833QvrnFm';

    public function testPutNode(): void
    {
        $response = $this->runGetRequest(sprintf('/%s', self::DATA), self::TOKEN);
        $this->assertIsNodeResponse($response, 'Data');
        $data = $this->getBody($response)['data'];
        $this->assertArrayHasKey('scenario', $data);
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasKey('createdAt', $data);
        $this->assertArrayHasKey('updatedAt', $data);
        $this->assertArrayHasNoNullValues($data);

        $response = $this->runPatchRequest(
            sprintf('/%s', self::DATA),
            self::TOKEN,
            [
                'new-property' => 'new value',
            ]
        );
        $this->assertNoContentResponse($response);

        $response = $this->runGetRequest(sprintf('/%s', self::DATA), self::TOKEN);
        $this->assertIsNodeResponse($response, 'Data');
        $data = $this->getBody($response)['data'];
        $this->assertArrayHasKey('scenario', $data);
        $this->assertArrayHasKey('createdAt', $data);
        $this->assertArrayHasKey('new-property', $data);
        $this->assertArrayHasKey('updatedAt', $data);
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasNoNullValues($data);
    }
}
