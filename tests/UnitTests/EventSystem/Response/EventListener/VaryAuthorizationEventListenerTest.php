<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\Attribute\EndpointWithoutAuthentication;
use App\EventSystem\Response\EventListener\VaryAuthorizationEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[CoversClass(VaryAuthorizationEventListener::class)]
class VaryAuthorizationEventListenerTest extends TestCase
{
    private function dispatchResponse(Request $request, int $requestType = HttpKernelInterface::MAIN_REQUEST, ?Response $response = null): Response
    {
        $response ??= new Response();
        (new VaryAuthorizationEventListener())->onKernelResponse(new ResponseEvent($this->createStub(KernelInterface::class), $request, $requestType, $response));

        return $response;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function methodProvider(): array
    {
        return [
            'GET' => ['GET', '/abc'],
            'HEAD' => ['HEAD', '/abc'],
            'POST' => ['POST', '/abc'],
            'PUT' => ['PUT', '/abc'],
            'PATCH' => ['PATCH', '/abc'],
            'DELETE' => ['DELETE', '/abc'],
            'PROPFIND' => ['PROPFIND', '/webdav/abc/'],
            'PROPPATCH' => ['PROPPATCH', '/webdav/abc/'],
            'MKCOL' => ['MKCOL', '/webdav/abc/'],
        ];
    }

    #[DataProvider('methodProvider')]
    public function testResponsesVaryByAuthorization(string $method, string $uri): void
    {
        $this->assertSame(['Authorization'], $this->dispatchResponse(Request::create($uri, $method))->getVary());
    }

    public function testKeepsOtherValues(): void
    {
        $response = new Response();
        $response->setVary('Origin');

        $this->assertSame(['Origin', 'Authorization'], $this->dispatchResponse(Request::create('/abc'), response: $response)->getVary());
    }

    public function testAnswersToOptionsAreLeftAlone(): void
    {
        $this->assertSame([], $this->dispatchResponse(Request::create('/abc', 'OPTIONS'))->getVary());
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $this->assertSame([], $this->dispatchResponse(Request::create('/abc'), HttpKernelInterface::SUB_REQUEST)->getVary());
    }

    public function testEndpointsWithoutAuthenticationAreLeftAlone(): void
    {
        $request = Request::create('/token', 'POST');
        $listener = new VaryAuthorizationEventListener();
        $listener->onKernelController(new ControllerEvent(
            $this->createStub(KernelInterface::class),
            #[EndpointWithoutAuthentication]
            fn () => true,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        ));

        $this->assertSame([], $this->dispatchResponse($request)->getVary());
    }

    public function testOtherEndpointsAreNotMarked(): void
    {
        $request = Request::create('/abc');
        (new VaryAuthorizationEventListener())->onKernelController(new ControllerEvent(
            $this->createStub(KernelInterface::class),
            fn () => true,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        ));

        $this->assertFalse($request->attributes->has(VaryAuthorizationEventListener::ATTRIBUTE_INDEPENDENT_OF_TOKEN));
        $this->assertSame(['Authorization'], $this->dispatchResponse($request)->getVary());
    }
}
