<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyReset\EventListener;

use App\EventSystem\ElementPropertyReset\Event\ElementPropertyResetEvent;
use App\EventSystem\ElementPropertyReset\EventListener\UserElementPropertyResetEventListener;
use App\Type\NodeElement;
use App\Type\RelationElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(UserElementPropertyResetEventListener::class)]
class UserElementPropertyResetEventListenerTest extends TestCase
{
    public function testUserKeepsPasswordHashAndRoles(): void
    {
        $event = new ElementPropertyResetEvent((new NodeElement())->setLabel('User'));
        (new UserElementPropertyResetEventListener())->onElementPropertyResetEvent($event);
        $this->assertEqualsCanonicalizing(['_passwordHash', '_roles'], $event->getPropertyNamesWhichAreKept());
    }

    public function testOtherElementsAreNotTouched(): void
    {
        $listener = new UserElementPropertyResetEventListener();

        $nodeEvent = new ElementPropertyResetEvent((new NodeElement())->setLabel('Data'));
        $listener->onElementPropertyResetEvent($nodeEvent);
        $this->assertSame([], $nodeEvent->getPropertyNamesWhichAreKept());

        $relationEvent = new ElementPropertyResetEvent(new RelationElement());
        $listener->onElementPropertyResetEvent($relationEvent);
        $this->assertSame([], $relationEvent->getPropertyNamesWhichAreKept());
    }
}
