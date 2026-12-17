<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * PROPPATCH changes nothing, so the tree of the scenario `endpoint.webdav.propfind` is reused and stays as it is.
 */
#[Group('test')]
class ProppatchWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavPropfindOwnerAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavPropfindReaderAaa';
    private const string ROOT = '02IiNr0GPz4ZRKSENaMaxr8PGbsTAL2Ql7ECE';

    private function proppatch(string $uri, string $body, ?string $token = self::TOKEN): ResponseInterface
    {
        return $this->runUploadRequest('PROPPATCH', $uri, $body, $token, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function update(string $inner): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><D:propertyupdate xmlns:D="DAV:" xmlns:X="urn:example">'.$inner.'</D:propertyupdate>';
    }

    private function xpath(ResponseInterface $response): DOMXPath
    {
        $this->assertSame(207, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringStartsWith('application/xml', $response->getHeaderLine('Content-Type'));
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getBody()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');

        return $xpath;
    }

    public function testProtectedPropertyCanNotBeSet(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $before = $this->runRequest('GET', '/'.self::ROOT, self::TOKEN);

        $xpath = $this->xpath($this->proppatch($uri, $this->update('<D:set><D:prop><D:getlastmodified>Mon, 14 Dec 2026 10:00:00 GMT</D:getlastmodified></D:prop></D:set>')));

        $this->assertSame('/webdav/'.self::ROOT.'/hello.txt', $xpath->evaluate('string(/D:multistatus/D:response/D:href)'));
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"][D:error/D:cannot-modify-protected-property]/D:prop/D:getlastmodified')->length);
        // nothing changed
        $this->assertSame((string) $before->getBody(), (string) $this->runRequest('GET', '/'.self::ROOT, self::TOKEN)->getBody());
        $this->assertSame(
            'Hello from a PROPFIND file.'."\n",
            (string) $this->runRequest('GET', $uri, self::TOKEN)->getBody()
        );
    }

    public function testNotAllPropertiesFailTheSameWay(): void
    {
        $body = $this->update(
            '<D:set><D:prop><D:displayname>other</D:displayname><X:color>red</X:color></D:prop></D:set>'
            .'<D:remove><D:prop><X:size/></D:prop></D:remove>'
        );
        $xpath = $this->xpath($this->proppatch($this->webDavPath(self::ROOT, 'hello.txt'), $body));

        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"][D:error/D:cannot-modify-protected-property]/D:prop/D:displayname')->length);
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"][not(D:error)]/D:prop/*[local-name()="color"]')->length);
        // the request is atomic, so the removal which would have worked is a failed dependency
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 424 Failed Dependency"]/D:prop/*[local-name()="size"]')->length);
        $this->assertSame(0, $xpath->query('//D:propstat[D:status="HTTP/1.1 200 OK"]')->length);
    }

    public function testRemovingMissingPropertyIsASuccess(): void
    {
        $xpath = $this->xpath($this->proppatch($this->webDavPath(self::ROOT, 'folder').'/', $this->update('<D:remove><D:prop><X:color/></D:prop></D:remove>')));

        $this->assertSame('/webdav/'.self::ROOT.'/folder/', $xpath->evaluate('string(/D:multistatus/D:response/D:href)'));
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 200 OK"]/D:prop/*[local-name()="color"]')->length);
        $this->assertSame(1, $xpath->query('//D:propstat')->length);
    }

    public function testRootCollection(): void
    {
        $xpath = $this->xpath($this->proppatch($this->webDavPath(self::ROOT), $this->update('<D:set><D:prop><D:creationdate>2026-01-01T00:00:00Z</D:creationdate></D:prop></D:set>')));

        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 403 Forbidden"]/D:prop/D:creationdate')->length);
    }

    public function testInvalidBodies(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $bodies = [
            'empty' => '',
            'not xml' => 'hello',
            'wrong root' => '<D:propfind xmlns:D="DAV:"><D:allprop/></D:propfind>',
            'no instruction' => $this->update(''),
            'unknown instruction' => $this->update('<D:add><D:prop><D:displayname/></D:prop></D:add>'),
            'external entity' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><D:propertyupdate xmlns:D="DAV:"><D:set><D:prop><D:displayname>&xxe;</D:displayname></D:prop></D:set></D:propertyupdate>',
            'too large' => $this->update('<D:remove><D:prop><X:color/></D:prop></D:remove>').str_repeat(' ', 70000),
        ];
        foreach ($bodies as $name => $body) {
            $response = $this->proppatch($uri, $body);
            $this->assertIsProblemResponse($response, 400);
            $this->assertStringNotContainsString('root:', (string) $response->getBody(), $name);
        }
    }

    public function testReaderMayNotChangeAnything(): void
    {
        $body = $this->update('<D:remove><D:prop><X:color/></D:prop></D:remove>');

        $this->assertIsProblemResponse($this->proppatch($this->webDavPath(self::ROOT, 'hello.txt'), $body, self::READER_TOKEN), 403);
        // a file which can't be read does not exist
        $this->assertIsProblemResponse($this->proppatch($this->webDavPath(self::ROOT, 'secret.txt'), $body, self::READER_TOKEN), 404);
    }

    public function testMissingPathInvalidTokenAndAnonymousUser(): void
    {
        $body = $this->update('<D:remove><D:prop><X:color/></D:prop></D:remove>');

        $this->assertIsProblemResponse($this->proppatch($this->webDavPath(self::ROOT, 'unknown.txt'), $body), 404);
        $this->assertIsProblemResponse($this->proppatch($this->webDavPath(self::ROOT), $body, 'thisTokenDoesNotExist'), 401);
        // PROPPATCH is not a safe method: with `ANONYMOUS_USER_READONLY` (the default) the anonymous user is refused, with
        // the challenge so that WebDAV clients ask for credentials
        $this->assertContains($this->proppatch($this->webDavPath(self::ROOT), $body, null)->getStatusCode(), [401, 403, 404]);
    }

    public function testOptionsAnnouncesProppatch(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT), self::TOKEN);

        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
        $this->assertContains('PROPPATCH', array_map('trim', explode(',', $response->getHeaderLine('Allow'))));
    }
}
