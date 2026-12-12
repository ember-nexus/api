<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\NameElementPropertyChangeEventListener;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\WebDav\MultiPartExtensionRegistry;
use App\Service\WebDav\WebDavNameService;
use App\Type\Uuid;
use Beste\Psr\Log\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(NameElementPropertyChangeEventListener::class)]
class NameElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function listener(): NameElementPropertyChangeEventListener
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');

        return new NameElementPropertyChangeEventListener(
            new WebDavNameService(TestLogger::create(), new MultiPartExtensionRegistry()),
            new Client400BadContentExceptionFactory($urlGenerator->reveal())
        );
    }

    public function testNormalNamesAndOtherPropertiesAreIgnored(): void
    {
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['name' => 'report.pdf']));
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['description' => Uuid::generate()->toString()]));
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['name' => null]));
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['name' => 'Foo (x7Kq9mPa).pdf']));
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['name' => Uuid::generate()->toString()]));
        $this->listener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Test', null, ['name' => 'copy of '.Uuid::generate()->toString().' final']));
        $this->addToAssertionCount(1);
    }

    public function testNameEndingWithFullUuidInParenthesesIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->listener()->onElementPropertyChangeEvent(
            new ElementPropertyChangeEvent('Test', null, ['name' => 'copy ('.Uuid::generate()->toString().')'])
        );
    }
}
