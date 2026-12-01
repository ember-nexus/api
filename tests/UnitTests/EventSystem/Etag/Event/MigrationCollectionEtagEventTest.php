<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Etag\Event;

use App\EventSystem\Etag\Event\MigrationCollectionEtagEvent;
use App\Type\Etag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(MigrationCollectionEtagEvent::class)]
class MigrationCollectionEtagEventTest extends TestCase
{
    public function testEventWithEtagAndWithNull(): void
    {
        $event = new MigrationCollectionEtagEvent();
        $this->assertNull($event->getEtag());

        $etag = new Etag('someEtag');
        $event->setEtag($etag);
        $this->assertSame($etag, $event->getEtag());

        $event->setEtag(null);
        $this->assertNull($event->getEtag());
    }
}
