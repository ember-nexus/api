<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Schema;

use App\Type\Schema\MigrationStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(MigrationStatus::class)]
class MigrationStatusTest extends TestCase
{
    public function testTransitions(): void
    {
        $this->assertTrue(MigrationStatus::PENDING->canBeQueued());
        $this->assertTrue(MigrationStatus::FAILED->canBeQueued());
        $this->assertFalse(MigrationStatus::QUEUED->canBeQueued());
        $this->assertFalse(MigrationStatus::RUNNING->canBeQueued());
        $this->assertFalse(MigrationStatus::SUCCEEDED->canBeQueued());
        $this->assertFalse(MigrationStatus::CANCELLED->canBeQueued());

        $this->assertTrue(MigrationStatus::PENDING->canBeCancelled());
        $this->assertTrue(MigrationStatus::QUEUED->canBeCancelled());
        $this->assertTrue(MigrationStatus::FAILED->canBeCancelled());
        $this->assertFalse(MigrationStatus::RUNNING->canBeCancelled());
        $this->assertFalse(MigrationStatus::SUCCEEDED->canBeCancelled());

        $this->assertTrue(MigrationStatus::SUCCEEDED->isFinished());
        $this->assertTrue(MigrationStatus::CANCELLED->isFinished());
        $this->assertFalse(MigrationStatus::FAILED->isFinished());
    }
}
