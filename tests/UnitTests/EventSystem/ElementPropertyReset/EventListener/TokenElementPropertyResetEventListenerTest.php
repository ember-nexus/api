<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyReset\EventListener;

use App\EventSystem\ElementPropertyReset\Event\ElementPropertyResetEvent;
use App\EventSystem\ElementPropertyReset\EventListener\TokenElementPropertyResetEventListener;
use App\Type\NodeElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(TokenElementPropertyResetEventListener::class)]
class TokenElementPropertyResetEventListenerTest extends TestCase
{
    public function testTokenKeepsItsCapabilitiesWhenReset(): void
    {
        $event = new ElementPropertyResetEvent((new NodeElement())->setLabel('Token'));
        (new TokenElementPropertyResetEventListener())->onElementPropertyResetEvent($event);
        $this->assertContains('capabilities', $event->getPropertyNamesWhichAreKept());
        $this->assertContains('hash', $event->getPropertyNamesWhichAreKept());
    }

    public function testOtherNodesAreNotTouched(): void
    {
        $event = new ElementPropertyResetEvent((new NodeElement())->setLabel('Data'));
        (new TokenElementPropertyResetEventListener())->onElementPropertyResetEvent($event);
        $this->assertSame([], $event->getPropertyNamesWhichAreKept());
    }
}
