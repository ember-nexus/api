<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Service\WebDav\WebDavLockXmlWriter;
use App\Type\Lock\ElementLock;
use App\Type\Lock\LockScope;
use App\Type\Uuid;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use XMLWriter;

#[Small]
#[CoversClass(WebDavLockXmlWriter::class)]
class WebDavLockXmlWriterTest extends TestCase
{
    public function testLockResponse(): void
    {
        $lock = new ElementLock('opaquelocktoken:abc12345', Uuid::generate(), LockScope::SHARED, "o\u{1}wner <&>", 60, time() + 60);

        $xml = (new WebDavLockXmlWriter())->buildLockResponse($lock, '/webdav/root/a%20b.txt');

        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($xml));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');
        $this->assertSame(1, $xpath->query('/D:prop/D:lockdiscovery/D:activelock/D:lockscope/D:shared')->length);
        $this->assertSame('0', $xpath->evaluate('string(//D:activelock/D:depth)'));
        $this->assertSame('owner <&>', $xpath->evaluate('string(//D:activelock/D:owner)'));
        $this->assertSame('opaquelocktoken:abc12345', $xpath->evaluate('string(//D:activelock/D:locktoken/D:href)'));
        $this->assertSame('/webdav/root/a%20b.txt', $xpath->evaluate('string(//D:activelock/D:lockroot/D:href)'));
        $this->assertMatchesRegularExpression('/^Second-(59|60)$/', $xpath->evaluate('string(//D:activelock/D:timeout)'));
    }

    public function testTokensAreOnlyWrittenIfVisible(): void
    {
        $lock = new ElementLock('opaquelocktoken:abc12345', Uuid::generate(), LockScope::EXCLUSIVE, null, 60, time() + 60);
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startElementNs('D', 'lockdiscovery', 'DAV:');
        (new WebDavLockXmlWriter())->writeLockDiscovery($writer, [$lock], [], '/webdav/a');
        $writer->endElement();

        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($writer->outputMemory()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');
        $this->assertSame(1, $xpath->query('//D:activelock')->length);
        $this->assertSame(0, $xpath->query('//D:locktoken')->length);
        $this->assertSame(0, $xpath->query('//D:owner')->length);
    }
}
