<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsGeometryPreference;
use App\EventSystem\Controller\EventListener\GeometryPreferenceControllerEventListener;
use App\Service\ResponsePreferenceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(GeometryPreferenceControllerEventListener::class)]
class GeometryPreferenceControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createEvent(Request $request, bool $withAttribute, int $requestType = HttpKernelInterface::MAIN_REQUEST): ControllerEvent
    {
        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            static fn () => true,
            $request,
            $requestType
        );
        $request->attributes->set('_controller_attributes', $withAttribute ? [new EndpointSupportsGeometryPreference()] : []);

        return $event;
    }

    private function createRequest(): Request
    {
        $request = new Request();
        $request->headers->set('Prefer', 'geometry=wkt');

        return $request;
    }

    public function testPreferenceIsReadForEndpointsWithTheAttribute(): void
    {
        $service = new ResponsePreferenceService();

        (new GeometryPreferenceControllerEventListener($service))->onKernelController($this->createEvent($this->createRequest(), true));

        $this->assertSame('wkt', $service->getGeometryFormat());
        $this->assertSame('geometry=wkt', $service->getPreferenceApplied());
        $this->assertSame(['wkt'], $service->getEtagVariants());
    }

    public function testEndpointsWithoutTheAttributeIgnoreThePreference(): void
    {
        $service = new ResponsePreferenceService();

        (new GeometryPreferenceControllerEventListener($service))->onKernelController($this->createEvent($this->createRequest(), false));

        $this->assertSame('geojson', $service->getGeometryFormat());
        $this->assertNull($service->getPreferenceApplied());
        $this->assertSame([], $service->getEtagVariants());
    }

    public function testSubRequestsAreIgnored(): void
    {
        $service = new ResponsePreferenceService();

        (new GeometryPreferenceControllerEventListener($service))->onKernelController($this->createEvent($this->createRequest(), true, HttpKernelInterface::SUB_REQUEST));

        $this->assertNull($service->getPreferenceApplied());
    }

    public function testUnknownValuesAreIgnored(): void
    {
        $service = new ResponsePreferenceService();
        $request = new Request();
        $request->headers->set('Prefer', 'geometry=svg, respond-async');

        (new GeometryPreferenceControllerEventListener($service))->onKernelController($this->createEvent($request, true));

        $this->assertSame('geojson', $service->getGeometryFormat());
        $this->assertNull($service->getPreferenceApplied());
    }
}
