<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\EventListener;

use App\EventSystem\Etag\Event\SchemaRevisionsCollectionEtagEvent;
use App\EventSystem\Etag\EventListener\LiveSchemaRevisionsCollectionEtagEventListener;
use App\Service\EtagCalculatorService;
use App\Type\Etag;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(LiveSchemaRevisionsCollectionEtagEventListener::class)]
class LiveSchemaRevisionsCollectionEtagEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testEtagIsCalculatedAndStopsPropagation(): void
    {
        $id = Uuid::fromString('02IiNr0G8viOVKkPBgDF3SqTNzjPCjqQzuDAf');
        $event = new SchemaRevisionsCollectionEtagEvent($id);
        $etag = new Etag('someEtag');
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateSchemaRevisionsCollectionEtag($id)->shouldBeCalledOnce()->willReturn($etag);

        (new LiveSchemaRevisionsCollectionEtagEventListener($calculator->reveal()))->onSchemaRevisionsCollectionEtagEvent($event);

        $this->assertSame($etag, $event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }

    public function testNoEtagIsPassedOn(): void
    {
        $id = Uuid::fromString('02IiNr0G8viOVKkPBgDF3SqTNzjPCjqQzuDAf');
        $event = new SchemaRevisionsCollectionEtagEvent($id);
        $calculator = $this->prophesize(EtagCalculatorService::class);
        $calculator->calculateSchemaRevisionsCollectionEtag($id)->shouldBeCalledOnce()->willReturn(null);

        (new LiveSchemaRevisionsCollectionEtagEventListener($calculator->reveal()))->onSchemaRevisionsCollectionEtagEvent($event);

        $this->assertNull($event->getEtag());
        $this->assertTrue($event->isPropagationStopped());
    }
}
