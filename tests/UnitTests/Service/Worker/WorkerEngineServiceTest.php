<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerEngineService;
use App\Service\Worker\WorkerService;
use App\Service\Worker\WorkerTypePatternService;
use App\Service\Worker\WorkerVersionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;

#[Small]
#[CoversClass(WorkerEngineService::class)]
class WorkerEngineServiceTest extends TestCase
{
    use ProphecyTrait;

    private function buildEngineWithoutExtension(): WorkerEngineService
    {
        return new class($this->prophesize(WorkerService::class)->reveal(), $this->prophesize(WorkerVersionService::class)->reveal(), $this->prophesize(WorkerTypePatternService::class)->reveal(), new NullLogger()) extends WorkerEngineService {
            public function isAvailable(): bool
            {
                return false;
            }
        };
    }

    public function testWithoutTheExtensionNothingMatches(): void
    {
        $result = $this->buildEngineWithoutExtension()->match(1, 'postCreate', 'File', WorkerEngineService::MODE_ALL);

        self::assertSame(['hasCandidates' => false, 'matches' => [], 'errors' => []], $result);
    }

    public function testWithoutTheExtensionTheHighestNonEmptyPriorityIsPicked(): void
    {
        $engine = $this->buildEngineWithoutExtension();
        $order = ['high', 'normal', 'low'];
        $weights = ['high' => 6, 'normal' => 3, 'low' => 1];

        self::assertSame('normal', $engine->pickPriority('w', $order, $weights, ['low', 'normal']));
        self::assertSame('low', $engine->pickPriority('w', $order, $weights, ['low']));
        self::assertNull($engine->pickPriority('w', $order, $weights, []));
    }
}
