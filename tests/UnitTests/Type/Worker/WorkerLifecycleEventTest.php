<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Worker;

use App\Type\Uuid;
use App\Type\Worker\JobScope;
use App\Type\Worker\WorkerLifecycleEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WorkerLifecycleEvent::class)]
#[CoversClass(JobScope::class)]
class WorkerLifecycleEventTest extends TestCase
{
    public function testTheMessageHasNamesAndNoValues(): void
    {
        $id = Uuid::generate();
        $event = new WorkerLifecycleEvent(
            'update',
            $id,
            'File',
            ['title' => 'secret'],
            ['title' => 'older secret'],
            ['title' => 'secret', 'file' => ['content' => 'x']],
            ['size' => 12, 'mimeType' => 'image/png', 'extension' => 'png', 'sha256' => 'abc'],
        );

        self::assertSame([
            'elementId' => $id->toString(),
            'elementType' => 'File',
            'event' => 'update',
            'changes' => ['title', 'file'],
            'file' => ['sha256' => 'abc', 'size' => 12, 'mimeType' => 'image/png'],
        ], $event->toMessage());
    }

    public function testMessageWithoutFile(): void
    {
        $message = (new WorkerLifecycleEvent('delete', Uuid::generate(), 'Data'))->toMessage();

        self::assertNull($message['file']);
        self::assertSame([], $message['changes']);
    }

    public function testJobScopeContainsItsElementsOnly(): void
    {
        $inScope = Uuid::generate();
        $scope = new JobScope('job', 'worker', 1, Uuid::generate(), [$inScope->toString()]);

        self::assertTrue($scope->contains($inScope));
        self::assertFalse($scope->contains(Uuid::generate()));
    }
}
