<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EmberNexusBundle\Service;

use EmberNexusBundle\Service\WorkersConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WorkersConfiguration::class)]
class WorkersConfigurationTest extends TestCase
{
    public function testBackoffUsesTheLastEntryForLaterAttempts(): void
    {
        $configuration = new WorkersConfiguration();

        self::assertSame(180, $configuration->getBackoffInSecondsForAttempt(2));
        self::assertSame(600, $configuration->getBackoffInSecondsForAttempt(3));
        self::assertSame(3600, $configuration->getBackoffInSecondsForAttempt(4));
        self::assertSame(3600, $configuration->getBackoffInSecondsForAttempt(9));
    }

    public function testEmptyBackoffMeansNoDelay(): void
    {
        self::assertSame(0, (new WorkersConfiguration(backoffInSeconds: []))->getBackoffInSecondsForAttempt(2));
    }
}
