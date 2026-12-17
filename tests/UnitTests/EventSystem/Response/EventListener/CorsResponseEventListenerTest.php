<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Response\EventListener;

use App\Controller\Element\GetElementController;
use App\EventSystem\Response\EventListener\CorsResponseEventListener;
use App\Service\CorsService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Small]
#[CoversClass(CorsResponseEventListener::class)]
class CorsResponseEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function handle(?array $allowedOrigins, Request $request, int $requestType = HttpKernelInterface::MAIN_REQUEST, ?Response $response = null): Response
    {
        $response ??= new Response();
        $event = new ResponseEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            $request,
            $requestType,
            $response
        );
        $listener = new CorsResponseEventListener(
            new CorsService((new EmberNexusConfiguration())->setCorsAllowedOrigins($allowedOrigins))
        );
        $listener->onKernelResponse($event);

        return $response;
    }

    public function testSubRequestsAreIgnored(): void
    {
        $response = $this->handle(null, new Request(), HttpKernelInterface::SUB_REQUEST);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function testParrotModeSendsOriginBackAndVariesByIt(): void
    {
        $request = Request::create('/', server: ['HTTP_ORIGIN' => 'https://app.example.com']);
        $response = $this->handle(null, $request);

        $this->assertSame('https://app.example.com', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(['Origin'], $response->headers->all('Vary'));
    }

    public function testWildcardDoesNotVary(): void
    {
        $request = Request::create('/', server: ['HTTP_ORIGIN' => 'https://app.example.com']);
        $response = $this->handle(['*'], $request);

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Vary'));
    }

    public function testUnlistedOriginGetsNoAllowOriginHeaderButVaries(): void
    {
        $request = Request::create('/', server: ['HTTP_ORIGIN' => 'https://evil.example.com']);
        $response = $this->handle(['https://app.example.com'], $request);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertSame(['Origin'], $response->headers->all('Vary'));
    }

    public function testNeverAllowsCredentials(): void
    {
        $request = Request::create('/', server: ['HTTP_ORIGIN' => 'https://app.example.com']);

        $this->assertFalse($this->handle(null, $request)->headers->has('Access-Control-Allow-Credentials'));
    }

    public function testHeadersAreLimitedToTheMatchedController(): void
    {
        $request = Request::create('/');
        $request->attributes->set('_controller', GetElementController::class.'::getElement');
        $response = $this->handle(null, $request);

        $this->assertSame('Authorization, Content-Type, If-Match, If-None-Match, Prefer', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('ETag, Preference-Applied', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertFalse($response->headers->has('Access-Control-Max-Age'));
    }

    public function testChallengeIsExposed(): void
    {
        $challenge = new Response('', 401, ['WWW-Authenticate' => 'Basic realm="Ember Nexus API"']);

        $response = $this->handle(null, Request::create('/does-not-exist'), response: $challenge);

        $this->assertSame('WWW-Authenticate', $response->headers->get('Access-Control-Expose-Headers'));
    }

    public function testChallengeIsExposedOnceNextToTheHeadersOfTheController(): void
    {
        $request = Request::create('/');
        $request->attributes->set('_controller', GetElementController::class.'::getElement');
        $challenge = new Response('', 401, ['WWW-Authenticate' => 'Basic realm="Ember Nexus API"']);

        $response = $this->handle(null, $request, response: $challenge);

        $this->assertSame('ETag, Preference-Applied, WWW-Authenticate', $response->headers->get('Access-Control-Expose-Headers'));
    }

    public function testRequestWithoutRouteOnlyGetsBaseHeaders(): void
    {
        $response = $this->handle(null, Request::create('/does-not-exist'));

        $this->assertSame('Authorization, Content-Type', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertFalse($response->headers->has('Access-Control-Expose-Headers'));
    }

    public function testPreflightResponseCanBeCached(): void
    {
        $response = $this->handle(null, Request::create('/', 'OPTIONS'));

        $this->assertSame('3600', $response->headers->get('Access-Control-Max-Age'));
    }
}
