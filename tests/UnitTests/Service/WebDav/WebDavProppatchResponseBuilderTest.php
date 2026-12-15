<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\WebDavProppatchResponseBuilder;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropertyUpdate;
use App\Type\WebDav\WebDavProppatchRequest;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WebDavProppatchResponseBuilder::class)]
#[CoversClass(WebDavProppatchRequest::class)]
#[CoversClass(WebDavPropertyUpdate::class)]
#[CoversClass(WebDavPropertyName::class)]
class WebDavProppatchResponseBuilderTest extends TestCase
{
    private function xpath(WebDavPropertyUpdate ...$updates): DOMXPath
    {
        $xml = (new WebDavProppatchResponseBuilder())->build(new WebDavProppatchRequest(array_values($updates)), '/webdav/root/file%20a.txt');
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($xml), 'the response is well-formed XML');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');

        return $xpath;
    }

    private function set(string $namespace, string $name): WebDavPropertyUpdate
    {
        return new WebDavPropertyUpdate(new WebDavPropertyName($namespace, $name), true);
    }

    private function remove(string $namespace, string $name): WebDavPropertyUpdate
    {
        return new WebDavPropertyUpdate(new WebDavPropertyName($namespace, $name), false);
    }

    public function testHrefIsWritten(): void
    {
        $xpath = $this->xpath($this->remove('urn:x', 'a'));

        $this->assertSame('/webdav/root/file%20a.txt', $xpath->evaluate('string(/D:multistatus/D:response/D:href)'));
    }

    public function testLivePropertiesAreProtected(): void
    {
        $xpath = $this->xpath($this->set('DAV:', 'getetag'), $this->remove('DAV:', 'resourcetype'), $this->set('DAV:', 'getetag'));

        $this->assertSame(1, $xpath->query('//D:propstat')->length);
        $this->assertSame('HTTP/1.1 403 Forbidden', $xpath->evaluate('string(//D:propstat/D:status)'));
        $this->assertSame(1, $xpath->query('//D:propstat/D:error/D:cannot-modify-protected-property')->length);
        $this->assertSame(1, $xpath->query('//D:propstat/D:prop/D:getetag')->length, 'a property is listed once');
        $this->assertSame(1, $xpath->query('//D:propstat/D:prop/D:resourcetype')->length);
    }

    public function testOtherPropertiesCanNotBeSet(): void
    {
        $xpath = $this->xpath($this->set('urn:x', 'color'), $this->set('', 'plain'));

        $this->assertSame('HTTP/1.1 403 Forbidden', $xpath->evaluate('string(//D:propstat/D:status)'));
        $this->assertSame(0, $xpath->query('//D:error')->length);
        $this->assertSame(1, $xpath->query('//D:prop/*[local-name()="color"][namespace-uri()="urn:x"]')->length);
        $this->assertSame(1, $xpath->query('//D:prop/*[local-name()="plain"][namespace-uri()=""]')->length);
    }

    public function testRemovingOtherPropertiesSucceeds(): void
    {
        $xpath = $this->xpath($this->remove('urn:x', 'color'), $this->remove('', 'plain'));

        $this->assertSame(1, $xpath->query('//D:propstat')->length);
        $this->assertSame('HTTP/1.1 200 OK', $xpath->evaluate('string(//D:propstat/D:status)'));
        $this->assertSame(2, $xpath->query('//D:propstat/D:prop/*')->length);
    }

    public function testOneFailureMakesTheRestAFailedDependency(): void
    {
        $xpath = $this->xpath($this->remove('urn:x', 'color'), $this->set('DAV:', 'displayname'), $this->set('urn:x', 'size'));

        $this->assertSame(0, $xpath->query('//D:propstat[D:status="HTTP/1.1 200 OK"]')->length);
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 424 Failed Dependency"]/D:prop/*[local-name()="color"]')->length);
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"][D:error]/D:prop/D:displayname')->length);
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"][not(D:error)]/D:prop/*[local-name()="size"]')->length);
        $this->assertSame(3, $xpath->query('//D:propstat')->length);
    }
}
