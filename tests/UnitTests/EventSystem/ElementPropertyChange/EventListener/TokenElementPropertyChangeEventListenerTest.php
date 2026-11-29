<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\TokenElementPropertyChangeEventListener;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(TokenElementPropertyChangeEventListener::class)]
class TokenElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testElementsWhichAreNotTokensAreIgnored(): void
    {
        self::expectNotToPerformAssertions();
        $event = new ElementPropertyChangeEvent('Test', null, ['name' => 'Test']);
        $eventListener = new TokenElementPropertyChangeEventListener(
            $this->prophesize(Client400ForbiddenPropertyExceptionFactory::class)->reveal()
        );
        $eventListener->onElementPropertyChangeEvent($event);
    }

    public function testTokensWithNoTokenOrTokenHashPropertiesAreIgnored(): void
    {
        self::expectNotToPerformAssertions();
        $event = new ElementPropertyChangeEvent('Token', null, ['name' => 'Test']);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())
            ->willReturn('http://example.com/url-to-error');
        $eventListener = new TokenElementPropertyChangeEventListener(
            new Client400ForbiddenPropertyExceptionFactory(
                $urlGenerator->reveal()
            )
        );
        $eventListener->onElementPropertyChangeEvent($event);
    }

    public function testTokenWithTokenPropertyTriggersException(): void
    {
        $event = new ElementPropertyChangeEvent('Token', null, ['token' => true]);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())
            ->willReturn('http://example.com/url-to-error');
        $eventListener = new TokenElementPropertyChangeEventListener(
            new Client400ForbiddenPropertyExceptionFactory(
                $urlGenerator->reveal()
            )
        );
        $this->expectException(Exception::class);
        $eventListener->onElementPropertyChangeEvent($event);
    }

    public function testTokenWithTokenHashPropertyTriggersException(): void
    {
        $event = new ElementPropertyChangeEvent('Token', null, ['_tokenHash' => true]);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())
            ->willReturn('http://example.com/url-to-error');
        $eventListener = new TokenElementPropertyChangeEventListener(
            new Client400ForbiddenPropertyExceptionFactory(
                $urlGenerator->reveal()
            )
        );
        $this->expectException(Exception::class);
        $eventListener->onElementPropertyChangeEvent($event);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedProperties(): iterable
    {
        foreach (TokenElementPropertyChangeEventListener::PROTECTED_PROPERTIES as $property) {
            yield $property => [$property];
        }
    }

    #[DataProvider('protectedProperties')]
    public function testEveryProtectedTokenPropertyTriggersException(string $property): void
    {
        $event = new ElementPropertyChangeEvent('Token', null, [$property => 'x']);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');
        $eventListener = new TokenElementPropertyChangeEventListener(new Client400ForbiddenPropertyExceptionFactory($urlGenerator->reveal()));
        $this->expectException(Exception::class);
        $eventListener->onElementPropertyChangeEvent($event);
    }

    public function testCapabilitiesOfTokensAreWriteOnce(): void
    {
        $this->assertContains('capabilities', TokenElementPropertyChangeEventListener::PROTECTED_PROPERTIES);
        $event = new ElementPropertyChangeEvent('Token', null, ['capabilities' => ['index.manage']]);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');
        $eventListener = new TokenElementPropertyChangeEventListener(new Client400ForbiddenPropertyExceptionFactory($urlGenerator->reveal()));
        $this->expectException(Exception::class);
        $eventListener->onElementPropertyChangeEvent($event);
    }
}
