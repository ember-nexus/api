<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Exception;

use App\Exception\Client424FailedDependencyException;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Client424FailedDependencyException::class)]
class Client424FailedDependencyExceptionTest extends TestCase
{
    public function testDefault(): void
    {
        $client424LockedException = new Client424FailedDependencyException(
            'type',
        );

        $this->assertSame('type', $client424LockedException->getType());
        $this->assertSame('Failed Dependency', $client424LockedException->getTitle());
        $this->assertSame(424, $client424LockedException->getStatus());
        $this->assertSame('The request depends on another one which failed.', $client424LockedException->getDetail());
        $this->assertNull($client424LockedException->getInstance());
        $this->assertSame('', $client424LockedException->getMessage());
        $this->assertNull($client424LockedException->getPrevious());
        $this->assertSame(0, $client424LockedException->getCode());
    }

    public function testGetter(): void
    {
        $client424LockedException = new Client424FailedDependencyException(
            'type',
            'title',
            123,
            'detail',
            'instance',
            null
        );

        $this->assertSame('type', $client424LockedException->getType());
        $this->assertSame('title', $client424LockedException->getTitle());
        $this->assertSame(123, $client424LockedException->getStatus());
        $this->assertSame('detail', $client424LockedException->getDetail());
        $this->assertSame('instance', $client424LockedException->getInstance());
        $this->assertSame('', $client424LockedException->getMessage());
        $this->assertNull($client424LockedException->getPrevious());
        $this->assertSame(0, $client424LockedException->getCode());
    }

    public function testWithPrevious(): void
    {
        try {
            throw new Exception('Test');
        } catch (Exception $exception) {
            $client424LockedException = new Client424FailedDependencyException(
                'type',
                'title',
                123,
                'detail',
                'instance',
                $exception
            );

            $this->assertSame('', $client424LockedException->getMessage());
            $this->assertSame($exception, $client424LockedException->getPrevious());
            $this->assertSame(0, $client424LockedException->getCode());
        }
    }
}
