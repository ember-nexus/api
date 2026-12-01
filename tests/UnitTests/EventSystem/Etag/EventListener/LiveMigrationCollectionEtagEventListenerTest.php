<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\EventListener;

use App\EventSystem\Etag\Event\MigrationCollectionEtagEvent;
use App\EventSystem\Etag\EventListener\LiveMigrationCollectionEtagEventListener;
use App\Service\EtagCalculatorService;
use App\Type\Etag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(LiveMigrationCollectionEtagEventListener::class)]
class LiveMigrationCollectionEtagEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testEtagIsCalculatedAndStopsPropagation(): void
    {
        $event = new MigrationCollectionEtagEvent();
        $etag = new Etag('someEtag');
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateMigrationCollectionEtag()->shouldBeCalledOnce()->willReturn($etag);

        (new LiveMigrationCollectionEtagEventListener($calculator->reveal()))->onMigrationCollectionEtagEvent($event);

        $this->assertSame($etag, $event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }

    public function testNoEtagIsPassedOn(): void
    {
        $event = new MigrationCollectionEtagEvent();
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateMigrationCollectionEtag()->shouldBeCalledOnce()->willReturn(null);

        (new LiveMigrationCollectionEtagEventListener($calculator->reveal()))->onMigrationCollectionEtagEvent($event);

        $this->assertNull($event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }
}
