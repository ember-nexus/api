<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsIdempotencyKey;
use App\EventSystem\Controller\EventListener\IdempotencyKeyControllerEventListener;
use App\Exception\Client409ConflictException;
use App\Exception\Client422UnprocessableContentException;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client422UnprocessableContentExceptionFactory;
use App\Security\AuthProvider;
use App\Service\IdempotencyKeyService;
use App\Type\IdempotencyRecord;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(IdempotencyKeyControllerEventListener::class)]
class IdempotencyKeyControllerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private const string USER_ID = '02IiNr0G8viOVKjn71oeH0BK5KarxzLjlnY4f';
    private const string KEY = 'a-key-of-enough-length';
    private const string TOKEN = 'token';

    /**
     * @return ObjectProphecy<IdempotencyKeyService>
     */
    private function createService(?IdempotencyRecord $record = null, ?string $key = self::KEY): ObjectProphecy
    {
        $service = $this->prophesize(IdempotencyKeyService::class);
        $service->getKeyFromRequest(Argument::any())->willReturn($key);
        $service->getFingerprint(Argument::cetera())->willReturn('fingerprint');
        $service->reserve(Argument::cetera())->willReturn($record ?? self::TOKEN);

        return $service;
    }

    /**
     * @param ObjectProphecy<IdempotencyKeyService> $service
     */
    private function createListener(ObjectProphecy $service): IdempotencyKeyControllerEventListener
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::fromString(self::USER_ID));
        $conflictFactory = $this->prophesize(Client409ConflictExceptionFactory::class);
        $conflictFactory->createFromDetail(Argument::cetera())->willReturn(new Client409ConflictException('type'));
        $unprocessableFactory = $this->prophesize(Client422UnprocessableContentExceptionFactory::class);
        $unprocessableFactory->createFromDetail(Argument::cetera())->willReturn(new Client422UnprocessableContentException('type'));

        return new IdempotencyKeyControllerEventListener(
            $service->reveal(),
            $authProvider->reveal(),
            $conflictFactory->reveal(),
            $unprocessableFactory->reveal()
        );
    }

    private function createControllerEvent(Request $request): ControllerEvent
    {
        $controller = #[EndpointSupportsIdempotencyKey]
        fn () => new Response('executed');

        return new ControllerEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $controller,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );
    }

    private function createResponseEvent(Request $request, Response $response): ResponseEvent
    {
        return new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );
    }

    public function testSuccessfulResponseIsStored(): void
    {
        $service = $this->createService();
        $service->complete(
            Argument::type(Uuid::class),
            self::KEY,
            self::TOKEN,
            Argument::that(fn (IdempotencyRecord $record) => 201 === $record->getStatus() && ['Cache-Control' => ['no-cache, private'], 'Location' => ['/abc']] === $record->getHeaders())
        )->shouldBeCalledOnce();
        $listener = $this->createListener($service);
        $request = Request::create('/', 'POST');

        $listener->onKernelController($this->createControllerEvent($request));
        $listener->onKernelResponse($this->createResponseEvent($request, new Response('', 201, ['Location' => '/abc', 'X-Other' => 'x'])));
    }

    public function testEveryLineOfTheStoredHeadersIsKept(): void
    {
        $headers = [
            'Cache-Control' => ['no-store, private'],
            'ETag' => ['"etag"'],
            'Expires' => ['Tue, 29 Dec 2026 12:00:00 GMT'],
            'Preference-Applied' => ['orphans=reject', 'workers=deferred'],
        ];
        $service = $this->createService();
        $service->complete(
            Argument::type(Uuid::class),
            self::KEY,
            self::TOKEN,
            Argument::that(fn (IdempotencyRecord $record) => $headers === $record->getHeaders())
        )->shouldBeCalledOnce();
        $listener = $this->createListener($service);
        $request = Request::create('/', 'POST');

        $listener->onKernelController($this->createControllerEvent($request));
        $listener->onKernelResponse($this->createResponseEvent($request, new Response('', 204, $headers)));
    }

    public function testClientErrorReleasesTheKey(): void
    {
        $service = $this->createService();
        $service->release(Argument::type(Uuid::class), self::KEY, self::TOKEN)->shouldBeCalledOnce();
        $service->complete(Argument::cetera())->shouldNotBeCalled();
        $listener = $this->createListener($service);
        $request = Request::create('/', 'POST');

        $listener->onKernelController($this->createControllerEvent($request));
        $listener->onKernelResponse($this->createResponseEvent($request, new Response('', 400)));
    }

    public function testServerErrorIsStored(): void
    {
        $service = $this->createService();
        $service->release(Argument::cetera())->shouldNotBeCalled();
        $service->complete(
            Argument::type(Uuid::class),
            self::KEY,
            self::TOKEN,
            Argument::that(fn (IdempotencyRecord $record) => 500 === $record->getStatus() && 'problem' === $record->getBody())
        )->shouldBeCalledOnce();
        $listener = $this->createListener($service);
        $request = Request::create('/', 'POST');

        $listener->onKernelController($this->createControllerEvent($request));
        $listener->onKernelResponse($this->createResponseEvent($request, new Response('problem', 500)));
    }

    public function testRequestWithoutKeyIsIgnored(): void
    {
        $service = $this->createService(key: null);
        $service->reserve(Argument::cetera())->shouldNotBeCalled();
        $service->complete(Argument::cetera())->shouldNotBeCalled();
        $listener = $this->createListener($service);
        $request = Request::create('/', 'POST');

        $listener->onKernelController($this->createControllerEvent($request));
        $listener->onKernelResponse($this->createResponseEvent($request, new Response()));
    }

    public function testStoredResponseIsReplayed(): void
    {
        $listener = $this->createListener($this->createService(new IdempotencyRecord('fingerprint', 201, ['Location' => ['/abc'], 'Preference-Applied' => ['orphans=reject', 'workers=deferred']])));
        $request = Request::create('/', 'POST');
        $event = $this->createControllerEvent($request);

        $listener->onKernelController($event);
        $response = ($event->getController())();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('/abc', $response->headers->get('Location'));
        $this->assertSame(['orphans=reject', 'workers=deferred'], $response->headers->all('Preference-Applied'));
        $this->assertSame('true', $response->headers->get('Idempotent-Replayed'));
        $this->assertSame([], $event->getAttributes(EndpointSupportsIdempotencyKey::class));
    }

    public function testRunningRequestIsAConflict(): void
    {
        $this->expectException(Client409ConflictException::class);

        $this->createListener($this->createService(new IdempotencyRecord('fingerprint')))
            ->onKernelController($this->createControllerEvent(Request::create('/', 'POST')));
    }

    public function testDifferentRequestIsUnprocessable(): void
    {
        $this->expectException(Client422UnprocessableContentException::class);

        $this->createListener($this->createService(new IdempotencyRecord('other', 201)))
            ->onKernelController($this->createControllerEvent(Request::create('/', 'POST')));
    }
}
