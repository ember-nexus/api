<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[Group('test')]
class PropfindWebDavTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavPropfindOwnerAaaa';
    private const string READER_TOKEN = 'secret-token:WebDavPropfindReaderAaa';
    private const string ROOT = '02IiNr0GPz4ZRKSENaMaxr8PGbsTAL2Ql7ECE';

    private function propfind(string $uri, ?string $depth = '1', string $body = '', string $token = self::TOKEN): ResponseInterface
    {
        $headers = null === $depth ? [] : ['Depth' => $depth];
        if ('' !== $body) {
            $headers['Content-Type'] = 'application/xml; charset=utf-8';
        }

        return $this->runUploadRequest('PROPFIND', $uri, $body, $token, $headers);
    }

    private function xpath(ResponseInterface $response, int $status = 207): DOMXPath
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringStartsWith('application/xml', $response->getHeaderLine('Content-Type'));
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getBody()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');

        return $xpath;
    }

    /**
     * @return list<string> hrefs of all responses, in order
     */
    private function hrefs(DOMXPath $xpath): array
    {
        $hrefs = [];
        foreach ($xpath->query('/D:multistatus/D:response/D:href') as $href) {
            $hrefs[] = $href->textContent;
        }

        return $hrefs;
    }

    private function value(DOMXPath $xpath, string $href, string $property): string
    {
        return $xpath->evaluate(sprintf('string(/D:multistatus/D:response[D:href=%s]/D:propstat/D:prop/D:%s)', $this->quote($href), $property));
    }

    private function quote(string $text): string
    {
        return "'".$text."'";
    }

    public function testDepthZeroOfCollection(): void
    {
        $response = $this->propfind($this->webDavPath(self::ROOT), '0');
        $xpath = $this->xpath($response);

        $this->assertSame(['/webdav/'.self::ROOT.'/'], $this->hrefs($xpath));
        $this->assertSame(1, $xpath->query('//D:resourcetype/D:collection')->length);
        $this->assertSame('webdav', $this->value($xpath, '/webdav/'.self::ROOT.'/', 'displayname'));
        $this->assertNotSame('', $this->value($xpath, '/webdav/'.self::ROOT.'/', 'getlastmodified'));
    }

    public function testDepthOneListsVisibleChildrenOnly(): void
    {
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT)));
        $base = '/webdav/'.self::ROOT.'/';

        $hrefs = $this->hrefs($xpath);
        $this->assertSame($base, $hrefs[0]);
        $children = array_slice($hrefs, 1);
        sort($children);
        $expected = [
            $base.'folder/',
            $base.'hello.txt',
            $base.'implicit-folder/',
            $base.'implicit.txt',
            $base.'report',
            $base.'secret.txt',
            $base.rawurlencode('Grüße & Co 100% #1.txt'),
            $base.'empty-element.txt',
        ];
        sort($expected);
        $this->assertSame($expected, $children);
        // the element without file and children is not part of the tree
        $this->assertNotContains($base.'invisible', $hrefs);
        $this->assertNotContains($base.'invisible/', $hrefs);
    }

    public function testPropertiesOfFileMatchTheDownload(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'hello.txt');
        $xpath = $this->xpath($this->propfind($uri, '0'));
        $head = $this->runHeadRequest($uri, self::TOKEN);
        $href = '/webdav/'.self::ROOT.'/hello.txt';

        $this->assertSame([$href], $this->hrefs($xpath));
        $this->assertSame((string) strlen("Hello from a PROPFIND file.\n"), $this->value($xpath, $href, 'getcontentlength'));
        $this->assertSame($head->getHeaderLine('Content-Length'), $this->value($xpath, $href, 'getcontentlength'));
        $this->assertStringStartsWith('text/plain', $this->value($xpath, $href, 'getcontenttype'));
        $this->assertSame($head->getHeaderLine('ETag'), $this->value($xpath, $href, 'getetag'));
        $this->assertSame($head->getHeaderLine('Last-Modified'), $this->value($xpath, $href, 'getlastmodified'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $this->value($xpath, $href, 'creationdate'));
        $this->assertSame(0, $xpath->query('//D:resourcetype/*')->length);
    }

    public function testDepthOneOnFileOnlyReturnsTheFile(): void
    {
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'hello.txt'), '1'));

        $this->assertCount(1, $this->hrefs($xpath));
    }

    public function testNestedFolderAndImplicitFolder(): void
    {
        $base = '/webdav/'.self::ROOT.'/';

        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'folder').'/'));
        $this->assertSame([$base.'folder/', $base.'folder/nested.txt', $base.'folder/sub/'], $this->hrefs($xpath));

        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'implicit-folder').'/'));
        $this->assertSame([$base.'implicit-folder/', $base.'implicit-folder/child.txt'], $this->hrefs($xpath));

        // an empty folder
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'folder', 'sub').'/'));
        $this->assertSame([$base.'folder/sub/'], $this->hrefs($xpath));
    }

    public function testCollectionWithoutTrailingSlashAnswersWithTheCanonicalHref(): void
    {
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'folder'), '0'));

        $this->assertSame(['/webdav/'.self::ROOT.'/folder/'], $this->hrefs($xpath));
    }

    public function testElementWithoutFile(): void
    {
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'empty-element.txt'), '0'));

        $this->assertSame(0, $xpath->query('//D:getcontentlength')->length);
        $this->assertSame(0, $xpath->query('//D:getetag')->length);
        $this->assertSame(1, $xpath->query('//D:resourcetype')->length);
    }

    public function testPropname(): void
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><D:propfind xmlns:D="DAV:"><D:propname/></D:propfind>';
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'hello.txt'), '0', $body));

        $this->assertGreaterThanOrEqual(5, $xpath->query('//D:prop/*')->length);
        $this->assertSame('', $xpath->evaluate('string(//D:getcontentlength)'));
    }

    public function testSelectedAndUnknownProperties(): void
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><D:propfind xmlns:D="DAV:" xmlns:X="urn:example"><D:prop><D:getcontentlength/><X:color/></D:prop></D:propfind>';
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'hello.txt'), '0', $body));

        $this->assertSame('28', $xpath->evaluate('string(//D:propstat[D:status="HTTP/1.1 200 OK"]/D:prop/D:getcontentlength)'));
        $this->assertSame(1, $xpath->query('//D:propstat[D:status="HTTP/1.1 404 Not Found"]/D:prop/*[local-name()="color"]')->length);
        $this->assertSame(0, $xpath->query('//D:getetag')->length);
    }

    public function testNamesAreEscapedAndEncoded(): void
    {
        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'Grüße & Co 100% #1.txt'), '0'));
        $href = '/webdav/'.self::ROOT.'/Gr%C3%BC%C3%9Fe%20%26%20Co%20100%25%20%231.txt';

        $this->assertSame([$href], $this->hrefs($xpath));
        $this->assertSame('Grüße & Co 100% #1.txt', $this->value($xpath, $href, 'displayname'));
    }

    public function testMissingAndInfiniteDepthAreRefused(): void
    {
        foreach ([null, 'infinity'] as $depth) {
            $response = $this->propfind($this->webDavPath(self::ROOT), $depth);
            $xpath = $this->xpath($response, 403);
            $this->assertSame(1, $xpath->query('/D:error/D:propfind-finite-depth')->length);
        }
    }

    public function testInvalidDepth(): void
    {
        $this->assertIsProblemResponse($this->propfind($this->webDavPath(self::ROOT), '2'), 400);
    }

    public function testInvalidBodies(): void
    {
        $uri = $this->webDavPath(self::ROOT);
        $bodies = [
            'not xml' => 'hello',
            'wrong root' => '<D:multistatus xmlns:D="DAV:"/>',
            'external entity' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><D:propfind xmlns:D="DAV:"><D:prop><D:displayname>&xxe;</D:displayname></D:prop></D:propfind>',
            'too large' => '<D:propfind xmlns:D="DAV:"><D:allprop/></D:propfind>'.str_repeat(' ', 70000),
        ];
        foreach ($bodies as $name => $body) {
            $response = $this->propfind($uri, '1', $body);
            $this->assertIsProblemResponse($response, 400);
            $this->assertStringNotContainsString('root:', (string) $response->getBody(), $name);
        }
    }

    public function testMissingPathAndInvalidToken(): void
    {
        $this->assertIsProblemResponse($this->propfind($this->webDavPath(self::ROOT, 'unknown.txt'), '0'), 404);
        $this->assertIsProblemResponse($this->propfind($this->webDavPath(self::ROOT), '0', '', 'thisTokenDoesNotExist'), 401);
    }

    public function testAnonymousUserIsNotRefusedButSeesNothingPrivate(): void
    {
        // PROPFIND is a safe method, so `ANONYMOUS_USER_READONLY` lets it pass; what the anonymous user may read is
        // decided by the access check alone, and the private tree does not exist for them: the root can't be read, which
        // is answered with a challenge so that clients ask for credentials
        $response = $this->runUploadRequest('PROPFIND', $this->webDavPath(self::ROOT), '', null, ['Depth' => '1']);
        $this->assertIsProblemResponse($response, 401);
        $this->assertSame(['Basic realm="Ember Nexus API", charset="UTF-8"'], $response->getHeader('WWW-Authenticate'));
    }

    public function testReaderOnlySeesWhatTheyMayRead(): void
    {
        $base = '/webdav/'.self::ROOT.'/';

        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT), '1', '', self::READER_TOKEN));
        $children = array_slice($this->hrefs($xpath), 1);
        sort($children);
        $this->assertSame([$base.'folder/', $base.'hello.txt'], $children);

        $xpath = $this->xpath($this->propfind($this->webDavPath(self::ROOT, 'folder').'/', '1', '', self::READER_TOKEN));
        $this->assertSame([$base.'folder/', $base.'folder/sub/'], $this->hrefs($xpath));

        // a file which can't be read does not exist, like for GET
        $this->assertIsProblemResponse($this->propfind($this->webDavPath(self::ROOT, 'secret.txt'), '0', '', self::READER_TOKEN), 404);
    }

    /**
     * Caches must never hand the file of one user to another one: a conditional request with the entity tag of a file
     * which the user can't read does not reveal it either, the answer is the 404 of a file which does not exist, not 304.
     */
    public function testConditionalRequestsDoNotRevealFilesWhichCanNotBeRead(): void
    {
        $uri = $this->webDavPath(self::ROOT, 'secret.txt');
        $etag = $this->runRequest('GET', $uri, self::TOKEN)->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);

        foreach (['*', $etag] as $ifNoneMatch) {
            $this->assertIsProblemResponse($this->runRequest('GET', $uri, self::READER_TOKEN, headers: ['If-None-Match' => $ifNoneMatch]), 404);
            // a response to HEAD has no body, which a problem response needs
            $this->assertSame(404, $this->runRequest('HEAD', $uri, self::READER_TOKEN, headers: ['If-None-Match' => $ifNoneMatch])->getStatusCode());
        }
    }

    public function testOptionsAnnouncesPropfind(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT), self::TOKEN);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
        $this->assertContains('PROPFIND', array_map('trim', explode(',', $response->getHeaderLine('Allow'))));
    }

    public function testPreflightOfPropfindAllowsTheDepthHeader(): void
    {
        $response = $this->runOptionsRequest($this->webDavPath(self::ROOT), null, [
            'Origin' => 'https://example.com',
            'Access-Control-Request-Method' => 'PROPFIND',
            'Access-Control-Request-Headers' => 'depth',
        ]);

        $this->assertStringContainsString('Depth', $response->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('PROPFIND', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }
}
