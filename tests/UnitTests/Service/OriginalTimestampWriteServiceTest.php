<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Service\OriginalTimestampWriteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Small]
#[CoversClass(OriginalTimestampWriteService::class)]
class OriginalTimestampWriteServiceTest extends TestCase
{
    public function testIsOnlyActiveWhileTheCallbackRuns(): void
    {
        $service = new OriginalTimestampWriteService();

        $this->assertFalse($service->isActive());
        $this->assertTrue($service->run(static fn (): bool => $service->isActive()));
        $this->assertFalse($service->isActive());

        $this->expectException(RuntimeException::class);
        try {
            $service->run(static fn () => throw new RuntimeException('failed'));
        } finally {
            $this->assertFalse($service->isActive());
        }
    }
}
