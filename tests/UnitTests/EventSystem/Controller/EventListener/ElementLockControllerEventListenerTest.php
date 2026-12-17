<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\EndpointRespectsElementLock;
use App\EventSystem\Controller\EventListener\ElementLockControllerEventListener;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementTypeService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockParentService;
use App\Type\AccessType;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(ElementLockControllerEventListener::class)]
#[CoversClass(EndpointRespectsElementLock::class)]
class ElementLockControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private const string ELEMENT_ID = '02IiNr0G8viOVKjn71oeH0BK5KarxzLjlnY4f';

    private ObjectProphecy $guard;
    private ObjectProphecy $accessChecker;

    private function createListener(?string $nodeLabel = 'File', bool $hasAccess = true): ElementLockControllerEventListener
    {
        $this->guard = $this->prophesize(ElementLockGuardService::class);
        $this->accessChecker = $this->prophesize(AccessChecker::class);
        $this->accessChecker->hasAccessToElement(Argument::cetera())->willReturn($hasAccess);
        $parents = $this->prophesize(ElementLockParentService::class);
        $parents->getFolderIds(Argument::cetera())->willReturn([]);
        $types = $this->prophesize(ElementTypeService::class);
        $types->resolveNodeLabel(Argument::cetera())->willReturn($nodeLabel);
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());

        return new ElementLockControllerEventListener($this->guard->reveal(), $parents->reveal(), $types->reveal(), $this->accessChecker->reveal(), $authProvider->reveal());
    }

    private function event(callable $controller, string $method = 'PATCH', string $path = '/'.self::ELEMENT_ID, int $type = HttpKernelInterface::MAIN_REQUEST, bool $withId = true): ControllerEvent
    {
        $request = Request::create($path, $method);
        if ($withId) {
            $request->attributes->set('id', self::ELEMENT_ID);
        }

        return new ControllerEvent($this->prophesize(HttpKernelInterface::class)->reveal(), $controller, $request, $type);
    }

    public function testLockOfExplicitElementIsChecked(): void
    {
        $listener = $this->createListener('Folder');
        $this->guard->assertNotLocked(Argument::type(Uuid::class))->shouldBeCalledOnce();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock(true)] fn () => true));
    }

    public function testElementEndpointsIgnoreOtherElements(): void
    {
        $listener = $this->createListener('Data');
        $this->guard->assertNotLocked(Argument::cetera())->shouldNotBeCalled();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock(true)] fn () => true));
    }

    public function testFileEndpointsCheckEveryElement(): void
    {
        $listener = $this->createListener('Data');
        $this->guard->assertNotLocked(Argument::cetera())->shouldBeCalledOnce();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true, 'DELETE', '/'.self::ELEMENT_ID.'/file'));
    }

    public function testDeletingTheFileOnlyNeedsUpdateAccess(): void
    {
        $listener = $this->createListener();
        $this->accessChecker->hasAccessToElement(Argument::type(Uuid::class), Argument::type(Uuid::class), AccessType::UPDATE)->willReturn(true)->shouldBeCalled();
        $this->guard->assertNotLocked(Argument::cetera())->shouldBeCalled();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true, 'DELETE', '/'.self::ELEMENT_ID.'/file'));
    }

    public function testRequestsWithoutAccessAreNotChecked(): void
    {
        $listener = $this->createListener('File', false);
        $this->guard->assertNotLocked(Argument::cetera())->shouldNotBeCalled();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true));
    }

    public function testDeletingAnElementChecksTheFoldersItIsPartOf(): void
    {
        $listener = $this->createListener();
        $this->guard->assertCanBeRemoved(Argument::type(Uuid::class), [])->shouldBeCalledOnce();
        $this->guard->assertNoDescendantLocked(Argument::type(Uuid::class))->shouldBeCalledOnce();
        $this->guard->assertNotLocked(Argument::cetera())->shouldBeCalledOnce();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true, 'DELETE'));
    }

    public function testOtherRequestsAreIgnored(): void
    {
        $listener = $this->createListener();
        $this->guard->assertNotLocked(Argument::cetera())->shouldNotBeCalled();

        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true, type: HttpKernelInterface::SUB_REQUEST));
        $listener->onKernelController($this->event(fn () => true));
        $listener->onKernelController($this->event(#[EndpointRespectsElementLock] fn () => true, withId: false));
    }
}
