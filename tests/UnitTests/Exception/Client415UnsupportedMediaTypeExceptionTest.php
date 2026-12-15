<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Exception;

use App\Exception\Client415UnsupportedMediaTypeException;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Client415UnsupportedMediaTypeException::class)]
class Client415UnsupportedMediaTypeExceptionTest extends TestCase
{
    public function testDefault(): void
    {
        $exception = new Client415UnsupportedMediaTypeException('type');

        $this->assertSame('type', $exception->getType());
        $this->assertSame('Unsupported Media Type', $exception->getTitle());
        $this->assertSame(415, $exception->getStatus());
        $this->assertSame('The content of the request is in a format which is not supported by the target resource.', $exception->getDetail());
        $this->assertNull($exception->getInstance());
        $this->assertSame('', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertSame(0, $exception->getCode());
        $this->assertSame([], $exception->getAdditionalProperties());
    }

    public function testGetter(): void
    {
        $exception = new Client415UnsupportedMediaTypeException(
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
            $exception = new Client415UnsupportedMediaTypeException(
                'type',
                previous: $previous,
            );

            $this->assertSame($previous, $exception->getPrevious());
        }
    }
}
