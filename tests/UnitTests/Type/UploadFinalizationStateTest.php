<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type;

use App\Type\UploadFinalizationState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(UploadFinalizationState::class)]
class UploadFinalizationStateTest extends TestCase
{
    public function testValues(): void
    {
        $this->assertSame('finalizing', UploadFinalizationState::FINALIZING->value);
        $this->assertSame('completed', UploadFinalizationState::COMPLETED->value);
        $this->assertSame('failed', UploadFinalizationState::FAILED->value);
    }

    public function testOnlyFinalizingIsNotTerminal(): void
    {
        $this->assertFalse(UploadFinalizationState::FINALIZING->isTerminal());
        $this->assertTrue(UploadFinalizationState::COMPLETED->isTerminal());
        $this->assertTrue(UploadFinalizationState::FAILED->isTerminal());
    }
}
