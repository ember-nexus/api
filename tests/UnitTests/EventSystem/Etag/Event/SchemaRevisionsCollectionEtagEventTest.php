<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\Event;

use App\EventSystem\Etag\Event\SchemaRevisionsCollectionEtagEvent;
use App\Type\Etag;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaRevisionsCollectionEtagEvent::class)]
class SchemaRevisionsCollectionEtagEventTest extends TestCase
{
    public function testEventWithEtagAndWithNull(): void
    {
        $id = Uuid::fromString('02IiNr0G8viOVKkPBgDF3SqTNzjPCjqQzuDAf');
        $event = new SchemaRevisionsCollectionEtagEvent($id);
        $this->assertNull($event->getEtag());

        $etag = new Etag('someEtag');
        $event->setEtag($etag);
        $this->assertSame($etag, $event->getEtag());
        $this->assertSame($id, $event->getSchemaId());

        $event->setEtag(null);
        $this->assertNull($event->getEtag());
    }
}
