<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Exception\EventListener;

use App\EventSystem\Exception\EventListener\WebDavAuthenticationChallengeExceptionEventListener;
use App\Exception\Client401UnauthorizedException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client423LockedException;
use App\Factory\Exception\Client401UnauthorizedExceptionFactory;
use App\Security\AuthProvider;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

#[Small]
#[CoversClass(WebDavAuthenticationChallengeExceptionEventListener::class)]
class WebDavAuthenticationChallengeExceptionEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private const string CHALLENGE = 'Basic realm="Ember Nexus API", charset="UTF-8"';

    private function handle(string $path, Throwable $throwable, bool $isAnonymous): Throwable
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->isAnonymous()->willReturn($isAnonymous);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://mock.dev/401');
        $listener = new WebDavAuthenticationChallengeExceptionEventListener(
            $authProvider->reveal(),
            new Client401UnauthorizedExceptionFactory($urlGenerator->reveal()),
        );
        $event = new ExceptionEvent(
            $this->prophesize(HttpKernelInterface::class)->reveal(),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable
        );

        $listener->onKernelException($event);

        return $event->getThrowable();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function webDavPathProvider(): array
    {
        return [
            'prefix' => ['/webdav'],
            'root' => ['/webdav/'],
            'path' => ['/webdav/02IiNr0FNRCky9I53sSBiBgOKbDlNP4zWuVQY/hello.txt'],
        ];
    }

    #[DataProvider('webDavPathProvider')]
    public function testUnauthorizedGetsChallenge(string $path): void
    {
        $original = new Client401UnauthorizedException('https://mock.dev/401');

        $result = $this->handle($path, $original, false);

        $this->assertSame($original, $result);
        $this->assertSame(['WWW-Authenticate' => self::CHALLENGE], $result instanceof Client401UnauthorizedException ? $result->getHeaders() : []);
    }

    public function testExistingHeadersOfUnauthorizedAreKept(): void
    {
        $original = (new Client401UnauthorizedException('https://mock.dev/401'))->setHeaders(['X-Demo' => 'demo']);

        $result = $this->handle('/webdav/a', $original, false);

        $this->assertInstanceOf(Client401UnauthorizedException::class, $result);
        $this->assertSame(['X-Demo' => 'demo', 'WWW-Authenticate' => self::CHALLENGE], $result->getHeaders());
    }

    public function testAnonymousUserWhichIsDeniedGetsUnauthorized(): void
    {
        $result = $this->handle('/webdav/a', new Client403ForbiddenException('https://mock.dev/403'), true);

        $this->assertInstanceOf(Client401UnauthorizedException::class, $result);
        $this->assertSame(401, $result->getStatus());
        $this->assertSame(['WWW-Authenticate' => self::CHALLENGE], $result->getHeaders());
    }

    public function testAuthenticatedUserWhichIsDeniedStaysDenied(): void
    {
        $denied = new Client403ForbiddenException('https://mock.dev/403');

        $this->assertSame($denied, $this->handle('/webdav/a', $denied, false));
    }

    public function testNotFoundOfAnonymousUserStays(): void
    {
        // clients rely on it to learn that a file does not exist yet, only an unreadable root is a denial
        $notFound = new Client404NotFoundException('https://mock.dev/404');

        $this->assertSame($notFound, $this->handle('/webdav/a', $notFound, true));
    }

    public function testOtherErrorsOfAnonymousUserStay(): void
    {
        $locked = new Client423LockedException('https://mock.dev/423');

        $this->assertSame($locked, $this->handle('/webdav/a', $locked, true));
    }

    public function testNonProblemExceptionsStay(): void
    {
        $exception = new Exception('demo');

        $this->assertSame($exception, $this->handle('/webdav/a', $exception, true));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherPathProvider(): array
    {
        return [
            'element' => ['/02IiNr0FNRCky9I53sSBiBgOKbDlNP4zWuVQY'],
            'me' => ['/me'],
            'prefix of another path' => ['/webdavs/a'],
        ];
    }

    #[DataProvider('otherPathProvider')]
    public function testOtherEndpointsAreNotChallenged(string $path): void
    {
        $unauthorized = new Client401UnauthorizedException('https://mock.dev/401');
        $notFound = new Client404NotFoundException('https://mock.dev/404');

        $this->assertSame($unauthorized, $this->handle($path, $unauthorized, true));
        $this->assertSame([], $unauthorized->getHeaders());
        $this->assertSame($notFound, $this->handle($path, $notFound, true));
    }
}
