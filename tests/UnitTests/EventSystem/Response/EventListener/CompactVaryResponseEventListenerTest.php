<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\EventSystem\Response\EventListener\CompactVaryResponseEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[CoversClass(CompactVaryResponseEventListener::class)]
class CompactVaryResponseEventListenerTest extends TestCase
{
    private function dispatch(Response $response): Response
    {
        $kernel = $this->createStub(KernelInterface::class);
        (new CompactVaryResponseEventListener())->onKernelResponse(new ResponseEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    public function testMergesLinesDeduplicatedInStableOrder(): void
    {
        $response = new Response();
        $response->setVary('Origin', false);
        $response->setVary('Authorization', false);
        $response->setVary('prefer, origin', false);

        $this->dispatch($response);

        $this->assertSame(['Origin, Authorization, prefer, Accept-Encoding'], $response->headers->all('Vary'));
    }

    public function testAcceptEncodingIsNotDuplicated(): void
    {
        $response = new Response();
        $response->setVary('accept-encoding', false);
        $response->setVary('Origin', false);

        $this->dispatch($response);

        $this->assertSame(['accept-encoding, Origin'], $response->headers->all('Vary'));
    }

    public function testWildcardWins(): void
    {
        $response = new Response();
        $response->setVary('Origin', false);
        $response->setVary('*', false);

        $this->dispatch($response);

        $this->assertSame(['*'], $response->headers->all('Vary'));
    }

    public function testNoVaryHeaderStaysAbsent(): void
    {
        $response = $this->dispatch(new Response());

        $this->assertFalse($response->headers->has('Vary'));
    }
}
