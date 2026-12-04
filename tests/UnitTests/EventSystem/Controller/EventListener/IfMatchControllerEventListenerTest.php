<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsEtag;
use App\EventSystem\Controller\EventListener\IfMatchControllerEventListener;
use App\Exception\Client400BadContentException;
use App\Exception\Client412PreconditionFailedException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Service\EtagService;
use App\Type\Etag;
use App\Type\EtagType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(IfMatchControllerEventListener::class)]
class IfMatchControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testControllerWithoutEndpointSupportsEtagAttributeAreIgnored(): void
    {
        self::expectNotToPerformAssertions();

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            function () {},
            new Request(),
            HttpKernelInterface::MAIN_REQUEST
        );

        $eventListener = new IfMatchControllerEventListener(
            $this->prophesize(EtagService::class)->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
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

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndNoIfMatchHeaderIsSkipped(): void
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

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndNullIfMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', null);

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );
        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWeakIfMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', 'W/"someEtag"');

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

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndWrongIfMatchHeaderIsSkipped(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '"someOtherEtag"');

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

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndIfMatchHeaderIsWorking(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);
    }

    public function testControllerWithEtagAndMultipleIfMatchHeaderIsWorking(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '"someOtherEtag", W/"someEtag", "someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $this->prophesize(Client412PreconditionFailedExceptionFactory::class)->reveal()
        );

        $eventListener->onKernelController($event);
    }

    public function testWildcardIfMatchPassesWithCurrentEtag(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '*');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(new Etag('someEtag'));

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->shouldNotBeCalled();

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertSame($closure, $event->getController());
    }

    public function testIfMatchWithoutCurrentFileEtagReturns412(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::FILE)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '*');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );

        $this->expectException(Client412PreconditionFailedException::class);
        $eventListener->onKernelController($event);
    }

    public function testIfMatchWithoutCurrentNonFileEtagIsIgnored(): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::CHILDREN_COLLECTION)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', '"someEtag"');

        $event = new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $closure,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->shouldBeCalledOnce()->willReturn(null);

        $client412PreconditionFailedExceptionFactory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $client412PreconditionFailedExceptionFactory->createFromTemplate()->shouldNotBeCalled();

        $eventListener = new IfMatchControllerEventListener(
            $etagService->reveal(),
            $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
            $client412PreconditionFailedExceptionFactory->reveal()
        );
        $eventListener->onKernelController($event);

        $this->assertSame($closure, $event->getController());
    }

    /**
     * @param array<string, string> $attributes
     */
    private function runListener(string $ifMatch, ?Etag $currentEtag, EtagType $etagType = EtagType::ELEMENT, array $attributes = []): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;
        if (EtagType::FILE === $etagType) {
            $closure = #[EndpointSupportsEtag(EtagType::FILE)]
            fn () => true;
        }
        if (EtagType::SCHEMA === $etagType) {
            $closure = #[EndpointSupportsEtag(EtagType::SCHEMA)]
            fn () => true;
        }
        $request = new Request(attributes: $attributes);
        $request->headers->set('If-Match', $ifMatch);
        $event = new ControllerEvent($this->prophesize(HttpKernelInterface::class)->reveal(), $closure, $request, HttpKernelInterface::MAIN_REQUEST);
        $etagService = $this->prophesize(EtagService::class);
        $etagService->getCurrentRequestEtag()->willReturn($currentEtag);
        $factory = $this->prophesize(Client412PreconditionFailedExceptionFactory::class);
        $factory->createFromTemplate()->willReturn(new Client412PreconditionFailedException('title'));

        (new IfMatchControllerEventListener($etagService->reveal(), $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(), $factory->reveal()))->onKernelController($event);
    }

    public function testEtagsOfTheReducedViewAndOfOtherFormatsMatchTheStateTheyAreDerivedFrom(): void
    {
        foreach (['"abc-min"', '"abc-min-wkt"', '"abc-wkt"', '"abc"', '"x", "abc-min"'] as $ifMatch) {
            $this->runListener($ifMatch, new Etag('abc'));
        }
        $this->addToAssertionCount(1);
    }

    public function testEtagsWithVariantsOfAnotherStateFail(): void
    {
        foreach (['"abd-min"', '"abd-min-wkt"', '"min"', '"abc-max"'] as $ifMatch) {
            try {
                $this->runListener($ifMatch, new Etag('abc'));
                $this->fail('Expected 412 for '.$ifMatch);
            } catch (Client412PreconditionFailedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testIfMatchOnASchemaWhichDoesNotExistYetReturns412(): void
    {
        $this->expectException(Client412PreconditionFailedException::class);
        $this->runListener('*', null, EtagType::SCHEMA, ['type' => 'Plant']);
    }

    public function testIfMatchOnAnElementWithoutCalculableEtagIsStillIgnored(): void
    {
        $this->runListener('"abc"', null, EtagType::ELEMENT, ['id' => '02IiNr0G8viOVKjbsoLbAzNdbleW5NVJZSwLP']);
        $this->addToAssertionCount(1);
    }

    private function runLimitTest(string $headerValue): void
    {
        $closure = #[EndpointSupportsEtag(EtagType::ELEMENT)]
        fn () => true;

        $request = new Request();
        $request->headers->set('If-Match', $headerValue);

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

        $eventListener = new IfMatchControllerEventListener(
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
