<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerChangeCollector;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WorkerChangeCollector::class)]
class WorkerChangeCollectorTest extends TestCase
{
    public function testTakeReturnsAndForgetsTheEntry(): void
    {
        $collector = new WorkerChangeCollector();
        $id = Uuid::generate();
        $collector->record($id, ['name' => 'new'], ['name' => 'old']);

        self::assertSame(['changes' => ['name' => 'new'], 'previous' => ['name' => 'old']], $collector->take($id));
        self::assertNull($collector->take($id));
    }

    public function testWritingAnElementSeveralTimesKeepsTheFirstPreviousAndMergesTheChanges(): void
    {
        $collector = new WorkerChangeCollector();
        $id = Uuid::generate();
        $collector->record($id, ['a' => 1, 'b' => 1], ['a' => 0]);
        $collector->record($id, ['b' => 2, 'c' => 3], ['a' => 1, 'b' => 1]);

        self::assertSame(['changes' => ['a' => 1, 'b' => 2, 'c' => 3], 'previous' => ['a' => 0]], $collector->take($id));
    }

    public function testCreatedElementsHaveNoPrevious(): void
    {
        $collector = new WorkerChangeCollector();
        $id = Uuid::generate();
        $collector->record($id, ['name' => 'x'], null);

        $entry = $collector->take($id);
        self::assertNotNull($entry);
        self::assertNull($entry['previous']);
    }

    public function testResetForgetsEverything(): void
    {
        $collector = new WorkerChangeCollector();
        $id = Uuid::generate();
        $collector->record($id, ['name' => 'x'], null);
        $collector->reset();

        self::assertNull($collector->take($id));
    }
}
