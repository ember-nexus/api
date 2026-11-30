<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\RequiresCapability;
use App\EventSystem\Controller\EventListener\RequiresCapabilityControllerEventListener;
use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Service\CapabilityService;
use App\Type\CapabilitySet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(RequiresCapabilityControllerEventListener::class)]
class RequiresCapabilityControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param list<string> $effectiveCapabilities
     */
    private function buildListener(array $effectiveCapabilities, bool $capabilitiesAreEvaluated = true): RequiresCapabilityControllerEventListener
    {
        $capabilityService = $this->prophesize(CapabilityService::class);
        if ($capabilitiesAreEvaluated) {
            $capabilityService->getEffectiveCapabilities()->willReturn(new CapabilitySet($effectiveCapabilities));
        } else {
            $capabilityService->getEffectiveCapabilities()->shouldNotBeCalled();
        }
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://example.com/error/403/forbidden');

        return new RequiresCapabilityControllerEventListener(
            $capabilityService->reveal(),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
        );
    }

    private function buildEvent(callable $controller, int $requestType = HttpKernelInterface::MAIN_REQUEST): ControllerEvent
    {
        return new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $controller,
            Request::create('/'),
            $requestType
        );
    }

    public function testEndpointsWithoutAttributeAreNotChecked(): void
    {
        $this->buildListener([], false)->onKernelController($this->buildEvent(function (): void {}));
        $this->addToAssertionCount(1);
    }

    public function testSubRequestsAreNotChecked(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        fn () => true;
        $this->buildListener([], false)->onKernelController($this->buildEvent($controller, HttpKernelInterface::SUB_REQUEST));
        $this->addToAssertionCount(1);
    }

    public function testRequestWithCapabilityIsAllowed(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        fn () => true;
        $this->buildListener(['index.manage'])->onKernelController($this->buildEvent($controller));
        $this->addToAssertionCount(1);
    }

    public function testRequestWithWildcardIsAllowed(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        fn () => true;
        $this->buildListener(['*'])->onKernelController($this->buildEvent($controller));
        $this->addToAssertionCount(1);
    }

    public function testRequestWithoutCapabilityIsForbidden(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        fn () => true;
        $this->expectException(Client403ForbiddenException::class);
        $this->buildListener(['role.assign'])->onKernelController($this->buildEvent($controller));
    }

    public function testRequestWithoutAnyCapabilityIsForbidden(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        fn () => true;
        $this->expectException(Client403ForbiddenException::class);
        $this->buildListener([])->onKernelController($this->buildEvent($controller));
    }

    public function testMultipleAttributesRequireAllCapabilities(): void
    {
        $controller = #[RequiresCapability('index.manage')]
        #[RequiresCapability('role.assign')]
        fn () => true;

        $this->buildListener(['index.manage', 'role.assign'])->onKernelController($this->buildEvent($controller));
        $this->addToAssertionCount(1);

        $this->expectException(Client403ForbiddenException::class);
        $this->buildListener(['index.manage'])->onKernelController($this->buildEvent($controller));
    }
}
