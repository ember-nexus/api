<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\NfcElementPropertyChangeEventListener;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(NfcElementPropertyChangeEventListener::class)]
class NfcElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function listener(): NfcElementPropertyChangeEventListener
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');

        return new NfcElementPropertyChangeEventListener(new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function normalizeProperties(array $properties): array
    {
        $event = new ElementPropertyChangeEvent('Test', null, $properties);
        $this->listener()->onElementPropertyChangeEvent($event);

        return $event->getChangedProperties();
    }

    public function testDecomposedStringsAreComposed(): void
    {
        $this->assertSame(['name' => "caf\u{00E9}.txt"], $this->normalizeProperties(['name' => "cafe\u{0301}.txt"]));
    }

    public function testNestedValuesAndKeysAreNormalized(): void
    {
        $result = $this->normalizeProperties(['list' => ["e\u{0301}", ['x' => "a\u{030A}"]], "e\u{0301}key" => 'v']);
        $this->assertSame(['list' => ["\u{00E9}", ['x' => "\u{00E5}"]], "\u{00E9}key" => 'v'], $result);
    }

    public function testOtherTypesAndComposedStringsStayUntouched(): void
    {
        $properties = ['int' => 5, 'float' => 1.5, 'bool' => true, 'null' => null, 'nfc' => "\u{00E9}", 'plain' => 'abc'];
        $this->assertSame($properties, $this->normalizeProperties($properties));
    }

    public function testInvalidUtf8IsLeftAsItIs(): void
    {
        $this->assertSame(['name' => "\xFF\xFE"], $this->normalizeProperties(['name' => "\xFF\xFE"]));
    }

    public function testWhitespaceIsKept(): void
    {
        $this->assertSame(['name' => '  a.txt  '], $this->normalizeProperties(['name' => '  a.txt  ']));
    }

    public function testKeysWhichCollideAfterNormalizationAreABadRequest(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->normalizeProperties(["\u{00E9}" => 'a', "e\u{0301}" => 'b']);
    }
}
