<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\EventSystem\Response\EventListener\EtagResponseEventListener;
use App\Service\EtagService;
use App\Type\Etag;
use App\Type\Response\CollectionResponse;
use App\Type\Response\ElementResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(EtagResponseEventListener::class)]
class EtagResponseEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testResponseOfUnknownTypeIsIgnored(): void
    {
        self::expectNotToPerformAssertions();

        $response = new Response('some content');

        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $this->prophesize(Request::class)->reveal(),
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );

        $eventListener = new EtagResponseEventListener(
            $this->prophesize(EtagService::class)->reveal()
        );
        $eventListener->onKernelResponse($event);
    }

    public function testCollectionResponseIsNotIgnored(): void
    {
        $response = new CollectionResponse();

        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $this->prophesize(Request::class)->reveal(),
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->doesViewDependOnToken()->willReturn(false);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $eventListener = new EtagResponseEventListener(
            $etagService->reveal()
        );
        $eventListener->onKernelResponse($event);
    }

    public function testElementResponseIsNotIgnored(): void
    {
        $response = new ElementResponse();

        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $this->prophesize(Request::class)->reveal(),
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->doesViewDependOnToken()->willReturn(false);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $eventListener = new EtagResponseEventListener(
            $etagService->reveal()
        );
        $eventListener->onKernelResponse($event);
    }

    public function testElementResponseAndEtagWillSetEtagOnResponse(): void
    {
        $response = new ElementResponse();

        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $this->prophesize(Request::class)->reveal(),
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->doesViewDependOnToken()->willReturn(false);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new EtagResponseEventListener(
            $etagService->reveal()
        );
        $eventListener->onKernelResponse($event);
        $this->assertTrue($response->headers->has('Etag'));
        $this->assertSame('"someEtag"', $response->headers->get('Etag'));
    }

    public function testResponsesWithAViewWhichDependsOnTheTokenVaryByAuthorization(): void
    {
        $response = new CollectionResponse();
        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $this->prophesize(Request::class)->reveal(),
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );
        $etagService = $this->prophesize(EtagService::class);
        $etagService->doesViewDependOnToken()->willReturn(true);
        $etagService->getCurrentRequestEtag()->willReturn(new Etag('abc-min'));

        (new EtagResponseEventListener($etagService->reveal()))->onKernelResponse($event);

        $this->assertSame(['Authorization'], $response->getVary());
        $this->assertSame('"abc-min"', $response->headers->get('ETag'));
    }
}
