<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Element;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class PutElementNodeTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:SuB0jXgi2sFAkC9su6ecr8';
    private const string DATA = '02IiNr0GOoKiPMMV7ZCqQAOEmsCEh8LMv6pbo';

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

        $response = $this->runPutRequest(
            sprintf('/%s', self::DATA),
            self::TOKEN,
            [
                'new-property' => 'new value',
                'scenario' => 'e3-01',
            ]
        );
        print_r((string) $response->getBody());
        $this->assertNoContentResponse($response);

        $response = $this->runGetRequest(sprintf('/%s', self::DATA), self::TOKEN);
        $this->assertIsNodeResponse($response, 'Data');
        $data = $this->getBody($response)['data'];
        $this->assertArrayHasKey('scenario', $data);
        $this->assertArrayHasKey('createdAt', $data);
        $this->assertArrayHasKey('new-property', $data);
        $this->assertArrayHasKey('updatedAt', $data);
        $this->assertArrayNotHasKey('name', $data);
        $this->assertArrayHasNoNullValues($data);
    }
}
