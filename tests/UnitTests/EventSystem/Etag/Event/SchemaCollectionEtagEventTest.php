<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\Event;

use App\EventSystem\Etag\Event\SchemaCollectionEtagEvent;
use App\Type\Etag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaCollectionEtagEvent::class)]
class SchemaCollectionEtagEventTest extends TestCase
{
    public function testEventWithEtagAndWithNull(): void
    {
        $event = new SchemaCollectionEtagEvent();
        $this->assertNull($event->getEtag());

        $etag = new Etag('someEtag');
        $event->setEtag($etag);
        $this->assertSame($etag, $event->getEtag());

        $event->setEtag(null);
        $this->assertNull($event->getEtag());
    }
}
