<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class EtagLimitTest extends BaseRequestTestCase
{
    private const string TOKEN = 'secret-token:M3WHIDj4q62EY0XiZFMLnv';
    private const string ID_DATA = '02IiNr0EPf9nVLAeSXQS6b16IfFg9aNoX8Vj4';
    private const string ETAG = '"Ab5tfHLLWiQ"';

    public function testIfMatchWithFiveEtagsIsAccepted(): void
    {
        $response = $this->runGetRequest(
            self::ID_DATA,
            self::TOKEN,
            [
                'If-Match' => sprintf('"a", "b", "c", "d", %s', self::ETAG),
            ]
        );
        $this->assertIsNodeResponse($response, 'Data');
    }

    public function testIfMatchWithMoreThanFiveEtagsIsRejected(): void
    {
        $response = $this->runGetRequest(
            self::ID_DATA,
            self::TOKEN,
            [
                'If-Match' => sprintf('"a", "b", "c", "d", "e", %s', self::ETAG),
            ]
        );
        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(
            "Header 'If-Match' must not contain more than 5 ETags, got 6.",
            $this->getBody($response)['detail']
        );
    }

    public function testIfNoneMatchWithFiveEtagsIsAccepted(): void
    {
        $response = $this->runGetRequest(
            self::ID_DATA,
            self::TOKEN,
            [
                'If-None-Match' => sprintf('"a", "b", "c", "d", %s', self::ETAG),
            ]
        );
        $this->assertSame(304, $response->getStatusCode());
    }

    public function testIfNoneMatchWithMoreThanFiveEtagsIsRejected(): void
    {
        $response = $this->runGetRequest(
            self::ID_DATA,
            self::TOKEN,
            [
                'If-None-Match' => sprintf('"a", "b", "c", "d", "e", %s', self::ETAG),
            ]
        );
        $this->assertIsProblemResponse($response, 400);
        $this->assertSame(
            "Header 'If-None-Match' must not contain more than 5 ETags, got 6.",
            $this->getBody($response)['detail']
        );
    }
}
