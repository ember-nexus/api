<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\Attribute\EndpointSupportsGeometryPreference;
use App\EventSystem\Response\EventListener\GeometryPreferenceResponseEventListener;
use App\Service\ResponsePreferenceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class GeometryPreferenceFixtureController
{
    #[EndpointSupportsGeometryPreference]
    public function supported(): void
    {
    }

    public function unsupported(): void
    {
    }
}

#[Small]
#[CoversClass(GeometryPreferenceResponseEventListener::class)]
class GeometryPreferenceResponseEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createEvent(string $controller, ?string $prefer, int $requestType = HttpKernelInterface::MAIN_REQUEST, ?ResponsePreferenceService $service = null): ResponseEvent
    {
        $request = new Request();
        $request->attributes->set('_controller', $controller);
        if (null !== $prefer) {
            $request->headers->set('Prefer', $prefer);
            $service?->applyFromRequest($request);
        }

        return new ResponseEvent($this->prophesize(HttpKernelInterface::class)->reveal(), $request, $requestType, new Response());
    }

    public function testSupportedEndpointVariesByPreferAndNamesTheAppliedPreference(): void
    {
        $service = new ResponsePreferenceService();
        $event = $this->createEvent(GeometryPreferenceFixtureController::class.'::supported', 'geometry=wkt', service: $service);

        (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);

        $this->assertSame(['Prefer'], $event->getResponse()->getVary());
        $this->assertSame('geometry=wkt', $event->getResponse()->headers->get('Preference-Applied'));
    }

    public function testVaryIsAppendedToExistingValues(): void
    {
        $service = new ResponsePreferenceService();
        $event = $this->createEvent(GeometryPreferenceFixtureController::class.'::supported', null);
        $event->getResponse()->setVary('Authorization');

        (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);

        $this->assertSame(['Authorization', 'Prefer'], $event->getResponse()->getVary());
    }

    public function testNoPreferenceAppliedMeansNoHeader(): void
    {
        $service = new ResponsePreferenceService();
        $event = $this->createEvent(GeometryPreferenceFixtureController::class.'::supported', null);

        (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);

        $this->assertSame(['Prefer'], $event->getResponse()->getVary());
        $this->assertFalse($event->getResponse()->headers->has('Preference-Applied'));
    }

    public function testEndpointWithoutTheAttributeIsUntouched(): void
    {
        $service = new ResponsePreferenceService();
        $event = $this->createEvent(GeometryPreferenceFixtureController::class.'::unsupported', 'geometry=wkt', service: $service);

        (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);

        $this->assertSame([], $event->getResponse()->getVary());
        $this->assertFalse($event->getResponse()->headers->has('Preference-Applied'));
    }

    public function testUnknownControllersAreUntouched(): void
    {
        $service = new ResponsePreferenceService();
        foreach (['', 'not-a-controller', 'Missing\\Class::method', GeometryPreferenceFixtureController::class.'::missing'] as $controller) {
            $event = $this->createEvent($controller, null);
            (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);
            $this->assertSame([], $event->getResponse()->getVary(), $controller);
        }
    }

    public function testSubRequestsAreUntouched(): void
    {
        $service = new ResponsePreferenceService();
        $event = $this->createEvent(GeometryPreferenceFixtureController::class.'::supported', null, HttpKernelInterface::SUB_REQUEST);

        (new GeometryPreferenceResponseEventListener($service))->onKernelResponse($event);

        $this->assertSame([], $event->getResponse()->getVary());
    }
}
