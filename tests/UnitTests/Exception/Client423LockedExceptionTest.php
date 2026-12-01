<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Exception;

use App\Exception\Client423LockedException;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Client423LockedException::class)]
class Client423LockedExceptionTest extends TestCase
{
    public function testDefault(): void
    {
        $client423LockedException = new Client423LockedException(
            'type',
        );

        $this->assertSame('type', $client423LockedException->getType());
        $this->assertSame('Locked', $client423LockedException->getTitle());
        $this->assertSame(423, $client423LockedException->getStatus());
        $this->assertSame('The resource is locked, try again later.', $client423LockedException->getDetail());
        $this->assertNull($client423LockedException->getInstance());
        $this->assertSame('', $client423LockedException->getMessage());
        $this->assertNull($client423LockedException->getPrevious());
        $this->assertSame(0, $client423LockedException->getCode());
    }

    public function testGetter(): void
    {
        $client423LockedException = new Client423LockedException(
            'type',
            'title',
            123,
            'detail',
            'instance',
            null
        );

        $this->assertSame('type', $client423LockedException->getType());
        $this->assertSame('title', $client423LockedException->getTitle());
        $this->assertSame(123, $client423LockedException->getStatus());
        $this->assertSame('detail', $client423LockedException->getDetail());
        $this->assertSame('instance', $client423LockedException->getInstance());
        $this->assertSame('', $client423LockedException->getMessage());
        $this->assertNull($client423LockedException->getPrevious());
        $this->assertSame(0, $client423LockedException->getCode());
    }

    public function testWithPrevious(): void
    {
        try {
            throw new Exception('Test');
        } catch (Exception $exception) {
            $client423LockedException = new Client423LockedException(
                'type',
                'title',
                123,
                'detail',
                'instance',
                $exception
            );

            $this->assertSame('', $client423LockedException->getMessage());
            $this->assertSame($exception, $client423LockedException->getPrevious());
            $this->assertSame(0, $client423LockedException->getCode());
        }
    }
}
