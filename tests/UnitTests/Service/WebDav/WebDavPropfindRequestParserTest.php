<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\WebDav\WebDavPropfindRequestParser;
use App\Service\WebDav\WebDavXmlBodyReader;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropfindMode;
use App\Type\WebDav\WebDavPropfindRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(WebDavPropfindRequestParser::class)]
#[CoversClass(WebDavPropfindRequest::class)]
#[CoversClass(WebDavPropertyName::class)]
class WebDavPropfindRequestParserTest extends TestCase
{
    use ProphecyTrait;

    private function parser(): WebDavPropfindRequestParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        $factory = new Client400BadContentExceptionFactory($urlGenerator->reveal());

        return new WebDavPropfindRequestParser(new WebDavXmlBodyReader($factory), $factory);
    }

    public function testEmptyBodyMeansAllProperties(): void
    {
        foreach (['', " \r\n"] as $body) {
            $request = $this->parser()->parse($body);
            $this->assertSame(WebDavPropfindMode::ALL_PROPERTIES, $request->mode);
            $this->assertSame([], $request->properties);
        }
    }

    public function testAllprop(): void
    {
        $request = $this->parser()->parse('<?xml version="1.0"?><D:propfind xmlns:D="DAV:"><D:allprop/></D:propfind>');

        $this->assertSame(WebDavPropfindMode::ALL_PROPERTIES, $request->mode);
    }

    public function testAllpropWithInclude(): void
    {
        $request = $this->parser()->parse('<propfind xmlns="DAV:"><allprop/><include><getetag/></include></propfind>');

        $this->assertSame(WebDavPropfindMode::ALL_PROPERTIES, $request->mode);
        $this->assertEquals([new WebDavPropertyName('DAV:', 'getetag')], $request->properties);
    }

    public function testPropname(): void
    {
        $request = $this->parser()->parse('<propfind xmlns="DAV:"><propname/></propfind>');

        $this->assertSame(WebDavPropfindMode::PROPERTY_NAMES, $request->mode);
    }

    public function testPropWithAnyNamespace(): void
    {
        $request = $this->parser()->parse(
            '<a:propfind xmlns:a="DAV:" xmlns:o="urn:other"><a:prop><a:getcontentlength/><o:custom/><plain xmlns=""/></a:prop></a:propfind>'
        );

        $this->assertSame(WebDavPropfindMode::SELECTED_PROPERTIES, $request->mode);
        $this->assertEquals([new WebDavPropertyName('DAV:', 'getcontentlength'), new WebDavPropertyName('urn:other', 'custom'), new WebDavPropertyName('', 'plain')], $request->properties);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBodyProvider(): array
    {
        return [
            'not xml' => ['hello'],
            'broken xml' => ['<propfind xmlns="DAV:"><allprop></propfind>'],
            'wrong root' => ['<multistatus xmlns="DAV:"/>'],
            'root in wrong namespace' => ['<propfind xmlns="urn:other"><allprop/></propfind>'],
            'no mode' => ['<propfind xmlns="DAV:"/>'],
            'unknown child' => ['<propfind xmlns="DAV:"><lockinfo/></propfind>'],
            'two modes' => ['<propfind xmlns="DAV:"><allprop/><propname/></propfind>'],
            'include without allprop' => ['<propfind xmlns="DAV:"><include/></propfind>'],
            'doctype' => ['<!DOCTYPE propfind><propfind xmlns="DAV:"><allprop/></propfind>'],
            'lower case doctype' => ['<!doctype propfind><propfind xmlns="DAV:"><allprop/></propfind>'],
            'external entity' => ['<?xml version="1.0"?><!DOCTYPE propfind [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><propfind xmlns="DAV:"><prop><x>&xxe;</x></prop></propfind>'],
            'entity expansion' => ['<!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;">]><propfind xmlns="DAV:"><prop><x>&lol2;</x></prop></propfind>'],
            'null byte' => ["<propfind xmlns=\"DAV:\"><allprop/></propfind>\0"],
        ];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBodiesAreRejected(string $body): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->parser()->parse($body);
    }

    public function testTooLargeBodyIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->parser()->parse('<propfind xmlns="DAV:"><allprop/></propfind>'.str_repeat(' ', WebDavXmlBodyReader::MAX_BODY_BYTES).'<!-- -->');
    }

    public function testTooManyPropertiesAreRejected(): void
    {
        $properties = str_repeat('<x/>', WebDavXmlBodyReader::MAX_PROPERTIES + 1);

        $this->expectException(Client400BadContentException::class);

        $this->parser()->parse(sprintf('<propfind xmlns="DAV:"><prop>%s</prop></propfind>', $properties));
    }

    public function testMaximumNumberOfPropertiesIsAccepted(): void
    {
        $properties = str_repeat('<x/>', WebDavXmlBodyReader::MAX_PROPERTIES);

        $request = $this->parser()->parse(sprintf('<propfind xmlns="DAV:"><prop>%s</prop></propfind>', $properties));

        $this->assertCount(WebDavXmlBodyReader::MAX_PROPERTIES, $request->properties);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedPropertyProvider(): array
    {
        return [
            'name starting with xml' => ['<D:propfind xmlns:D="DAV:"><D:prop><xmlFoo xmlns="urn:x"/></D:prop></D:propfind>'],
            'reserved xml namespace' => ['<D:propfind xmlns:D="DAV:"><D:prop><x:a xmlns:x="http://www.w3.org/XML/1998/namespace"/></D:prop></D:propfind>'],
            'namespace with a space' => ['<D:propfind xmlns:D="DAV:"><D:prop><a xmlns="urn:a b"/></D:prop></D:propfind>'],
            'namespace with an angle bracket' => ['<D:propfind xmlns:D="DAV:"><D:prop><a xmlns="urn:a&lt;b"/></D:prop></D:propfind>'],
            'overlong name' => ['<D:propfind xmlns:D="DAV:"><D:prop><'.str_repeat('a', 300).' xmlns="urn:a"/></D:prop></D:propfind>'],
            'overlong namespace' => ['<D:propfind xmlns:D="DAV:"><D:prop><a xmlns="urn:'.str_repeat('a', 300).'"/></D:prop></D:propfind>'],
        ];
    }

    #[DataProvider('unsupportedPropertyProvider')]
    public function testUnsupportedPropertyNamesAreRejected(string $body): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->parser()->parse($body);
    }

    public function testUnusualButValidPropertyNamesAreAccepted(): void
    {
        $request = $this->parser()->parse('<D:propfind xmlns:D="DAV:"><D:prop><a.b-c_d xmlns="urn:a?b=c&amp;d"/><Ünï xmlns="https://example.com/ns#"/><plain xmlns=""/></D:prop></D:propfind>');

        $this->assertEquals([
            new WebDavPropertyName('urn:a?b=c&d', 'a.b-c_d'),
            new WebDavPropertyName('https://example.com/ns#', 'Ünï'),
            new WebDavPropertyName('', 'plain'),
        ], $request->properties);
    }
}
