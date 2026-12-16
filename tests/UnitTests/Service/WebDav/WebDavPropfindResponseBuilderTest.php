<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\WebDavPropfindResponseBuilder;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropfindMode;
use App\Type\WebDav\WebDavPropfindRequest;
use App\Type\WebDav\WebDavResource;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavPropfindResponseBuilder::class)]
#[CoversClass(WebDavResource::class)]
#[CoversClass(WebDavPropertyName::class)]
class WebDavPropfindResponseBuilderTest extends TestCase
{
    private function file(): WebDavResource
    {
        return new WebDavResource(
            '/webdav/root/hello%20world.txt',
            false,
            'hello world.txt',
            new DateTimeImmutable('2026-12-14T10:11:12+01:00'),
            new DateTimeImmutable('2026-12-14T20:11:54+00:00'),
            29,
            'text/plain; charset=UTF-8',
            '"abc"'
        );
    }

    private function folder(): WebDavResource
    {
        return new WebDavResource('/webdav/root/folder/', true, 'folder', new DateTimeImmutable('2026-12-14T10:00:00Z'), new DateTimeImmutable('2026-12-14T11:00:00Z'));
    }

    private function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($xml), 'the response is well-formed XML');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');

        return $xpath;
    }

    public function testAllpropOfFileAndFolder(): void
    {
        $xml = new WebDavPropfindResponseBuilder()->build(new WebDavPropfindRequest(WebDavPropfindMode::ALL_PROPERTIES), [$this->folder(), $this->file()]);
        $xpath = $this->xpath($xml);

        $this->assertSame(2, $xpath->query('/D:multistatus/D:response')->length);
        $this->assertSame('/webdav/root/folder/', $xpath->evaluate('string(/D:multistatus/D:response[1]/D:href)'));
        $this->assertSame(1, $xpath->query('/D:multistatus/D:response[1]//D:resourcetype/D:collection')->length);
        $this->assertSame(0, $xpath->query('/D:multistatus/D:response[1]//D:getcontentlength')->length);
        $this->assertSame('2026-12-14T10:00:00Z', $xpath->evaluate('string(/D:multistatus/D:response[1]//D:creationdate)'));
        $this->assertSame('Mon, 14 Dec 2026 11:00:00 GMT', $xpath->evaluate('string(/D:multistatus/D:response[1]//D:getlastmodified)'));

        $this->assertSame('/webdav/root/hello%20world.txt', $xpath->evaluate('string(/D:multistatus/D:response[2]/D:href)'));
        $this->assertSame(0, $xpath->query('/D:multistatus/D:response[2]//D:resourcetype/*')->length);
        $this->assertSame('29', $xpath->evaluate('string(/D:multistatus/D:response[2]//D:getcontentlength)'));
        $this->assertSame('text/plain; charset=UTF-8', $xpath->evaluate('string(/D:multistatus/D:response[2]//D:getcontenttype)'));
        $this->assertSame('"abc"', $xpath->evaluate('string(/D:multistatus/D:response[2]//D:getetag)'));
        $this->assertSame('2026-12-14T09:11:12Z', $xpath->evaluate('string(/D:multistatus/D:response[2]//D:creationdate)'));
        $this->assertSame('hello world.txt', $xpath->evaluate('string(/D:multistatus/D:response[2]//D:displayname)'));
        $this->assertSame('HTTP/1.1 200 OK', $xpath->evaluate('string(/D:multistatus/D:response[2]/D:propstat/D:status)'));
        // exclusive and shared write locks are supported, none is active
        $this->assertSame(1, $xpath->query('/D:multistatus/D:response[2]//D:supportedlock')->length);
        $this->assertSame(2, $xpath->query('/D:multistatus/D:response[2]//D:supportedlock/D:lockentry')->length);
        $this->assertSame(1, $xpath->query('/D:multistatus/D:response[2]//D:supportedlock/D:lockentry/D:lockscope/D:exclusive')->length);
        $this->assertSame(1, $xpath->query('/D:multistatus/D:response[2]//D:supportedlock/D:lockentry/D:lockscope/D:shared')->length);
        $this->assertSame(0, $xpath->query('/D:multistatus/D:response[2]//D:lockdiscovery/*')->length);
    }

    public function testSelectedPropertiesSplitIntoFoundAndMissing(): void
    {
        $request = new WebDavPropfindRequest(WebDavPropfindMode::SELECTED_PROPERTIES, [
            new WebDavPropertyName('DAV:', 'getcontentlength'),
            new WebDavPropertyName('DAV:', 'getcontentlength'),
            new WebDavPropertyName('urn:other', 'custom'),
            new WebDavPropertyName('', 'plain'),
            new WebDavPropertyName('DAV:', 'getetag'),
        ]);
        $xpath = $this->xpath(new WebDavPropfindResponseBuilder()->build($request, [$this->folder()]));

        // a folder has no length and no etag
        $this->assertSame(0, $xpath->query('//D:propstat[D:status="HTTP/1.1 200 OK"]')->length);
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 404 Not Found"]')->length);
        $this->assertSame(4, $xpath->query('//D:propstat/D:prop/*')->length);
        $this->assertSame(1, $xpath->query('//D:propstat/D:prop/*[local-name()="custom" and namespace-uri()="urn:other"]')->length);
        $this->assertSame(1, $xpath->query('//D:propstat/D:prop/*[local-name()="plain" and namespace-uri()=""]')->length);

        $xpath = $this->xpath(new WebDavPropfindResponseBuilder()->build($request, [$this->file()]));
        $this->assertSame('29', $xpath->evaluate('string(//D:propstat[D:status="HTTP/1.1 200 OK"]/D:prop/D:getcontentlength)'));
        $this->assertSame(2, $xpath->query('//D:propstat[D:status="HTTP/1.1 404 Not Found"]/D:prop/*')->length);
    }

    public function testPropnameListsNamesWithoutValues(): void
    {
        $xpath = $this->xpath(new WebDavPropfindResponseBuilder()->build(new WebDavPropfindRequest(WebDavPropfindMode::PROPERTY_NAMES), [$this->file()]));

        $this->assertSame(9, $xpath->query('//D:prop/*')->length);
        $this->assertSame('', $xpath->evaluate('string(//D:getcontentlength)'));
        $this->assertSame(0, $xpath->query('//D:prop/D:resourcetype/*')->length);
    }

    public function testTextIsEscapedAndInvalidCharactersAreRemoved(): void
    {
        $resource = new WebDavResource('/webdav/root/a%26b.txt', false, "<script>&\"'\u{0}\u{1}ok", null, null, 1, 'text/plain', null);
        $xml = new WebDavPropfindResponseBuilder()->build(new WebDavPropfindRequest(WebDavPropfindMode::ALL_PROPERTIES), [$resource]);
        $xpath = $this->xpath($xml);

        $this->assertSame('<script>&"\'ok', $xpath->evaluate('string(//D:displayname)'));
        $this->assertStringNotContainsString('<script>', $xml);
        // properties which the resource lacks are not listed
        $this->assertSame(0, $xpath->query('//D:creationdate | //D:getlastmodified | //D:getetag')->length);
    }

    public function testErrorBody(): void
    {
        $xpath = $this->xpath(new WebDavPropfindResponseBuilder()->buildError('propfind-finite-depth'));

        $this->assertSame(1, $xpath->query('/D:error/D:propfind-finite-depth')->length);
    }

    public function testUnusualPropertyNamesStayWellFormed(): void
    {
        $properties = [
            new WebDavPropertyName('urn:a?b=c&d=e', 'a.b-c_d'),
            new WebDavPropertyName('https://example.com/ns#', 'Ünï'),
            new WebDavPropertyName('', 'plain'),
            new WebDavPropertyName('DAV:', 'displayname'),
            new WebDavPropertyName('DAV:', 'unknown'),
        ];
        $xml = new WebDavPropfindResponseBuilder()->build(new WebDavPropfindRequest(WebDavPropfindMode::SELECTED_PROPERTIES, $properties), [$this->file()]);
        $xpath = $this->xpath($xml);

        $this->assertSame(1, $xpath->query('//*[local-name()="a.b-c_d" and namespace-uri()="urn:a?b=c&d=e"]')->length);
        $this->assertSame(1, $xpath->query('//*[local-name()="Ünï" and namespace-uri()="https://example.com/ns#"]')->length);
        $this->assertSame(1, $xpath->query('//*[local-name()="plain" and namespace-uri()=""]')->length);
        $this->assertSame('hello world.txt', $xpath->evaluate('string(//D:displayname)'));
        $this->assertSame(5, $xpath->query('//D:propstat/D:prop/*')->length);
    }
}
