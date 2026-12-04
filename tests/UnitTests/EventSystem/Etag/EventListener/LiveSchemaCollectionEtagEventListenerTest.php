<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\EventListener;

use App\EventSystem\Etag\Event\SchemaCollectionEtagEvent;
use App\EventSystem\Etag\EventListener\LiveSchemaCollectionEtagEventListener;
use App\Service\EtagCalculatorService;
use App\Type\Etag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(LiveSchemaCollectionEtagEventListener::class)]
class LiveSchemaCollectionEtagEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testEtagIsCalculatedAndStopsPropagation(): void
    {
        $event = new SchemaCollectionEtagEvent();
        $etag = new Etag('someEtag');
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateSchemaCollectionEtag()->shouldBeCalledOnce()->willReturn($etag);

        (new LiveSchemaCollectionEtagEventListener($calculator->reveal()))->onSchemaCollectionEtagEvent($event);

        $this->assertSame($etag, $event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }

    public function testNoEtagIsPassedOn(): void
    {
        $event = new SchemaCollectionEtagEvent();
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateSchemaCollectionEtag()->shouldBeCalledOnce()->willReturn(null);

        (new LiveSchemaCollectionEtagEventListener($calculator->reveal()))->onSchemaCollectionEtagEvent($event);

        $this->assertNull($event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }
}
