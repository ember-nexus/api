<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsEtag;
use App\EventSystem\Controller\EventListener\IfNoneMatchControllerEventListener;
use App\Exception\Client400BadContentException;
use App\Exception\Client412PreconditionFailedException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Service\EtagService;
use App\Type\Etag;
use App\Type\EtagType;
use App\Type\Response\NotModifiedResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(IfNoneMatchControllerEventListener::class)]
class IfNoneMatchControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testControllerWithoutEndpointSupportsEtagAttributeAreIgnored(): void
    {
        $closure = function () {};

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            new Request(),
            HttpKernelInterface::MAIN_REQUEST
        );

        $eventListener = new IfNoneMatchControllerEventListener(
            $this->prophesize(EtagService::class)->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertSame($closure, $event->getController());
    }

    public function testControllerWithNoEtagIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            new Request(),
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertSame($closure, $event->getController());
    }

    public function testControllerWithEtagAndNoIfNoneMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
        $this->assertSame($closure, $event->getController());
    }

    public function testControllerWithEtagAndNullIfNoneMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', null);

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
        $this->assertSame($closure, $event->getController());
    }

    public function testControllerWithEtagAndIfNoneMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', '"someOtherEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);
        $this->assertSame($closure, $event->getController());
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns412ForPost(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns412ForPut(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('PUT');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns412ForPatch(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('PATCH');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns412ForDelete(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('DELETE');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns304ForGet(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('GET');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);

        $response = $event->getController()();
        $this->assertInstanceOf(NotModifiedResponse::class, $response);
    }

    public function testControllerWithEtagAndWrongIfNoneMatchHeaderReturns304ForHead(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('HEAD');
        $request->headers->set('If-None-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);

        $response = $event->getController()();
        $this->assertInstanceOf(NotModifiedResponse::class, $response);
    }

    public function testControllerWithWeakEtagAndWrongIfNoneMatchHeaderReturns304ForHead(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->setMethod('HEAD');
        $request->headers->set('If-None-Match', 'W/someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);

        $response = $event->getController()();
        $this->assertInstanceOf(NotModifiedResponse::class, $response);
    }

    public function testControllerWithEtagAndMultipleIfNoneMatchHeaderIsWorking(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', '"someOtherEtag",W/"someEtag","finalEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('finalEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);

        $response = $event->getController()();
        $this->assertInstanceOf(NotModifiedResponse::class, $response);
    }

    public function testControllerWithEtagAndMultipleIfNoneMatchHeaderAndBadWhitespaceIsWorking(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', '"someOtherEtag", W/"someEtag",    W/"finalEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('finalEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);

        $response = $event->getController()();
        $this->assertInstanceOf(NotModifiedResponse::class, $response);
    }

    public function testWildcardIfNoneMatchReturns304ForGet(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', '*');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertNotSame($closure, $event->getController());
        $this->assertInstanceOf(NotModifiedResponse::class, ($event->getController())());
    }

    public function testWildcardIfNoneMatchReturns412ForPost(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::FILE)]
        fn () => true;

        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('If-None-Match', '*');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);
        $eventListener->onKernelController($event);
    }

    public function testWildcardIfNoneMatchIsIgnoredWithoutCurrentEtag(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::FILE)]
        fn () => true;

        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('If-None-Match', '*');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertSame($closure, $event->getController());
    }

    private function runLimitTest(string $headerValue): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-None-Match', $headerValue);

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->willReturn(new Etag('someEtag'));

        $client400BadContentExceptionFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $client400BadContentExceptionFactory->createFromDetail(\Prophecy\Argument::any())->willReturn(new Client400BadContentException('title'));

        $eventListener = new IfNoneMatchControllerEventListener(
            $etagService->reveal(),
            $client400BadContentExceptionFactory->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
    }

    public function testFiveEtagsAreAccepted(): void
    {
        $this->expectNotToPerformAssertions();
        $this->runLimitTest('"a", "b", "c", "d", "someEtag"');
    }

    public function testMoreThanFiveEtagsAreRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->runLimitTest('"a", "b", "c", "d", "e", "someEtag"');
    }

    public function testMoreThanFiveEtagsAreRejectedEvenWithWildcard(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->runLimitTest('*, "a", "b", "c", "d", "e"');
    }
}
