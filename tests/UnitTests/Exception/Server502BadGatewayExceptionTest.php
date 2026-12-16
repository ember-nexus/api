<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Exception;

use App\Exception\Server502BadGatewayException;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Server502BadGatewayException::class)]
class Server502BadGatewayExceptionTest extends TestCase
{
    public function testDefault(): void
    {
        $exception = new Server502BadGatewayException('type');

        $this->assertSame('type', $exception->getType());
        $this->assertSame('Bad Gateway', $exception->getTitle());
        $this->assertSame(502, $exception->getStatus());
        $this->assertSame('The request refers to another server, which this server does not forward requests to.', $exception->getDetail());
        $this->assertNull($exception->getInstance());
        $this->assertSame('', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertSame(0, $exception->getCode());
        $this->assertSame([], $exception->getAdditionalProperties());
    }

    public function testGetter(): void
    {
        $exception = new Server502BadGatewayException(
            'type',
            'title',
            123,
            'detail',
            'instance',
            null,
            ['foo' => 'bar'],
        );

        $this->assertSame('type', $exception->getType());
        $this->assertSame('title', $exception->getTitle());
        $this->assertSame(123, $exception->getStatus());
        $this->assertSame('detail', $exception->getDetail());
        $this->assertSame('instance', $exception->getInstance());
        $this->assertSame('', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertSame(0, $exception->getCode());
        $this->assertSame(['foo' => 'bar'], $exception->getAdditionalProperties());
    }

    public function testWithPrevious(): void
    {
        try {
            throw new Exception('Test');
        } catch (Exception $previous) {
            $exception = new Server502BadGatewayException(
                'type',
                previous: $previous,
            );

            $this->assertSame($previous, $exception->getPrevious());
        }
    }
}
