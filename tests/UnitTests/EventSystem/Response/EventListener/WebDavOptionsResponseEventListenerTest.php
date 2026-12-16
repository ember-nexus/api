<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\EventSystem\Response\EventListener\WebDavOptionsResponseEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[CoversClass(WebDavOptionsResponseEventListener::class)]
class WebDavOptionsResponseEventListenerTest extends TestCase
{
    private function dispatch(string $method, string $uri, int $requestType = HttpKernelInterface::MAIN_REQUEST): Response
    {
        $response = new Response();
        $kernel = $this->createStub(KernelInterface::class);
        (new WebDavOptionsResponseEventListener())->onKernelResponse(new ResponseEvent($kernel, Request::create($uri, $method), $requestType, $response));

        return $response;
    }

    public function testAnnouncesWebDavClassOne(): void
    {
        $this->assertSame('1, 2', $this->dispatch('OPTIONS', '/webdav/abc/folder/')->headers->get('DAV'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function noHeaderProvider(): array
    {
        return [
            'other endpoint' => ['OPTIONS', '/some-id'],
            'path which only starts like it' => ['OPTIONS', '/webdavs/abc'],
            'other method' => ['GET', '/webdav/abc/'],
            'propfind' => ['PROPFIND', '/webdav/abc/'],
        ];
    }

    #[DataProvider('noHeaderProvider')]
    public function testOtherRequestsAreLeftAlone(string $method, string $uri): void
    {
        $this->assertFalse($this->dispatch($method, $uri)->headers->has('DAV'));
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $this->assertFalse($this->dispatch('OPTIONS', '/webdav/abc/', HttpKernelInterface::SUB_REQUEST)->headers->has('DAV'));
    }
}
