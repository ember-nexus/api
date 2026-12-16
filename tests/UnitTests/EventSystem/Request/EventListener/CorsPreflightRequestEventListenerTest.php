<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Request\EventListener;

use App\EventSystem\Request\EventListener\CorsPreflightRequestEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

#[Small]
#[CoversClass(CorsPreflightRequestEventListener::class)]
class CorsPreflightRequestEventListenerTest extends TestCase
{
    private function dispatch(string $uri, ?string $requestedMethod): RequestEvent
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('match')->willReturn(['_route' => 'some-route']);

        $request = Request::create($uri, 'OPTIONS');
        if (null !== $requestedMethod) {
            $request->headers->set('Access-Control-Request-Method', $requestedMethod);
        }
        $event = new RequestEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new CorsPreflightRequestEventListener($router))->onKernelRequest($event);

        return $event;
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function preflightProvider(): array
    {
        return [
            'preflight of a WebDAV URL' => ['/webdav/abc/file.txt', 'PUT'],
            'preflight of the WebDAV prefix' => ['/webdav', 'PROPFIND'],
            'other URL' => ['/some-id', 'GET'],
            'other URL without requested method' => ['/some-id', null],
            'path which only starts like WebDAV' => ['/webdavs/abc', null],
        ];
    }

    #[DataProvider('preflightProvider')]
    public function testPreflightRequestsAreAnswered(string $uri, ?string $requestedMethod): void
    {
        $event = $this->dispatch($uri, $requestedMethod);

        $this->assertSame(204, $event->getResponse()?->getStatusCode());
        $this->assertSame('some-route', $event->getRequest()->attributes->get('_route'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webDavProvider(): array
    {
        return [
            'prefix' => ['/webdav'],
            'prefix with slash' => ['/webdav/'],
            'path' => ['/webdav/abc/folder/'],
        ];
    }

    #[DataProvider('webDavProvider')]
    public function testWebDavRequestsAreLeftToTheController(string $uri): void
    {
        $this->assertNull($this->dispatch($uri, null)->getResponse());
    }
}
