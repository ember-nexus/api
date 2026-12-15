<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\WebDav\WebDavProppatchRequestParser;
use App\Service\WebDav\WebDavXmlBodyReader;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropertyUpdate;
use App\Type\WebDav\WebDavProppatchRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(WebDavProppatchRequestParser::class)]
#[CoversClass(WebDavXmlBodyReader::class)]
#[CoversClass(WebDavProppatchRequest::class)]
#[CoversClass(WebDavPropertyUpdate::class)]
#[CoversClass(WebDavPropertyName::class)]
class WebDavProppatchRequestParserTest extends TestCase
{
    use ProphecyTrait;

    private function parser(): WebDavProppatchRequestParser
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');
        $factory = new Client400BadContentExceptionFactory($urlGenerator->reveal());

        return new WebDavProppatchRequestParser(new WebDavXmlBodyReader($factory), $factory);
    }

    public function testSetAndRemoveKeepTheirOrder(): void
    {
        $request = $this->parser()->parse(
            '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:" xmlns:X="urn:example">'
            .'<D:set><D:prop><X:color>red</X:color><D:displayname>a</D:displayname></D:prop></D:set>'
            .'<D:remove><D:prop><X:size/></D:prop></D:remove>'
            .'</D:propertyupdate>'
        );

        $this->assertEquals([
            new WebDavPropertyUpdate(new WebDavPropertyName('urn:example', 'color'), true),
            new WebDavPropertyUpdate(new WebDavPropertyName('DAV:', 'displayname'), true),
            new WebDavPropertyUpdate(new WebDavPropertyName('urn:example', 'size'), false),
        ], $request->updates);
    }

    public function testValuesAreNotRead(): void
    {
        $request = $this->parser()->parse('<propertyupdate xmlns="DAV:"><set><prop><color xmlns="urn:example"><deep><deeper/></deep></color></prop></set></propertyupdate>');

        $this->assertCount(1, $request->updates);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBodyProvider(): array
    {
        return [
            'empty' => [''],
            'blank' => [" \r\n"],
            'not xml' => ['hello'],
            'wrong root' => ['<propfind xmlns="DAV:"><allprop/></propfind>'],
            'wrong namespace' => ['<propertyupdate xmlns="urn:other"><set><prop><a/></prop></set></propertyupdate>'],
            'no instruction' => ['<propertyupdate xmlns="DAV:"/>'],
            'empty instruction' => ['<propertyupdate xmlns="DAV:"><set><prop/></set></propertyupdate>'],
            'unknown instruction' => ['<propertyupdate xmlns="DAV:"><add><prop><a/></prop></add></propertyupdate>'],
            'instruction without prop' => ['<propertyupdate xmlns="DAV:"><set><a/></set></propertyupdate>'],
            'document type declaration' => ['<!DOCTYPE x [<!ENTITY e "v">]><propertyupdate xmlns="DAV:"><set><prop><a>&e;</a></prop></set></propertyupdate>'],
            'invalid property name' => ['<propertyupdate xmlns="DAV:"><set><prop><xmlfoo/></prop></set></propertyupdate>'],
            'too large' => ['<propertyupdate xmlns="DAV:"><remove><prop><a/></prop></remove></propertyupdate>'.str_repeat(' ', WebDavXmlBodyReader::MAX_BODY_BYTES)],
        ];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBodiesAreRejected(string $body): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->parser()->parse($body);
    }

    public function testTheLimitOfPropertiesCountsAllInstructions(): void
    {
        $half = str_repeat('<x/>', WebDavXmlBodyReader::MAX_PROPERTIES / 2);
        $body = static fn (int $extra): string => '<propertyupdate xmlns="DAV:"><set><prop>'.$half.'</prop></set><remove><prop>'.$half.str_repeat('<y/>', $extra).'</prop></remove></propertyupdate>';

        $this->assertCount(WebDavXmlBodyReader::MAX_PROPERTIES, $this->parser()->parse($body(0))->updates);

        $this->expectException(Client400BadContentException::class);
        $this->parser()->parse($body(1));
    }
}
