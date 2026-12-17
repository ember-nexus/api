<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\WebDav;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * LOCK and UNLOCK of WebDAV and what locks protect. The scenario `endpoint.webdav.lock` has an owner, a second user
 * ("other", whose token claims `lock.unlock`, but who has no role), an admin with the capability `lock.unlock` and a
 * user who may only read.
 */
#[Group('test')]
class LockWebDavTest extends BaseWebDavTestCase
{
    private const string OWNER = 'secret-token:WebDavLockOwnerAaaaaaa';
    private const string OTHER = 'secret-token:WebDavLockOtherAaaaaaa';
    private const string ADMIN = 'secret-token:WebDavLockAdminAaaaaaa';
    private const string READER = 'secret-token:WebDavLockReaderAaaaaa';
    private const string ROOT = '02IiNr0GQ0YXwRhzkqqZ1fADcu61xsjK8F9KK';

    private function lockBody(string $scope = 'exclusive', ?string $owner = 'test client'): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:'.$scope.'/></D:lockscope>'
            .'<D:locktype><D:write/></D:locktype>'.(null === $owner ? '' : '<D:owner>'.$owner.'</D:owner>').'</D:lockinfo>';
    }

    /**
     * @param array<string, string> $headers
     */
    private function lock(string $uri, string $token = self::OWNER, string $scope = 'exclusive', array $headers = []): ResponseInterface
    {
        return $this->runUploadRequest('LOCK', $uri, $this->lockBody($scope), $token, array_merge(['Content-Type' => 'application/xml; charset=utf-8'], $headers));
    }

    private function unlock(string $uri, string $lockToken, string $token = self::OWNER): ResponseInterface
    {
        return $this->runRequest('UNLOCK', $uri, $token, headers: ['Lock-Token' => '<'.$lockToken.'>']);
    }

    private function getLockToken(ResponseInterface $response): string
    {
        $this->assertTrue(in_array($response->getStatusCode(), [200, 201], true), (string) $response->getBody());
        $header = $response->getHeaderLine('Lock-Token');
        $this->assertMatchesRegularExpression('/^<opaquelocktoken:[0-9A-Za-z]{16,22}>$/', $header);

        return trim($header, '<>');
    }

    /**
     * @return array<string, string>
     */
    private function ifHeader(string $lockToken): array
    {
        return ['If' => '(<'.$lockToken.'>)'];
    }

    private function createFileInRoot(string $name, string $content = 'content'): array
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-'.bin2hex(random_bytes(4)));
        $fileId = $this->createChildWithFile(self::OWNER, $folderId, 'File', $name, $content);

        return [$folderId, $fileId, $this->webDavPath($folderId, $name)];
    }

    private function propfindXpath(string $uri, string $token, string $depth = '0'): DOMXPath
    {
        $response = $this->runRequest('PROPFIND', $uri, $token, headers: ['Depth' => $depth]);
        $this->assertSame(207, $response->getStatusCode());
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getBody()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');

        return $xpath;
    }

    public function testLockFileAnswersWithTokenAndActiveLock(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');

        $response = $this->lock($uri, headers: ['Timeout' => 'Second-120', 'Depth' => '0']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('application/xml', $response->getHeaderLine('Content-Type'));
        $lockToken = $this->getLockToken($response);
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getBody()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');
        $this->assertSame($lockToken, $xpath->evaluate('string(/D:prop/D:lockdiscovery/D:activelock/D:locktoken/D:href)'));
        $this->assertSame(1, $xpath->query('/D:prop/D:lockdiscovery/D:activelock/D:lockscope/D:exclusive')->length);
        $this->assertSame(1, $xpath->query('/D:prop/D:lockdiscovery/D:activelock/D:locktype/D:write')->length);
        $this->assertSame('0', $xpath->evaluate('string(/D:prop/D:lockdiscovery/D:activelock/D:depth)'));
        $this->assertSame('test client', $xpath->evaluate('string(/D:prop/D:lockdiscovery/D:activelock/D:owner)'));
        $this->assertMatchesRegularExpression('/^Second-(119|120)$/', $xpath->evaluate('string(/D:prop/D:lockdiscovery/D:activelock/D:timeout)'));
        $this->assertStringContainsString('/a.txt', $xpath->evaluate('string(/D:prop/D:lockdiscovery/D:activelock/D:lockroot/D:href)'));
    }

    public function testLockedFileCanOnlyBeChangedWithTheToken(): void
    {
        [, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'changed'), 423);
        $this->assertIsProblemResponse($this->putWebDav(self::OTHER, $uri, 'changed'), 423);
        $this->assertFileContent(self::OWNER, $fileId, 'content');

        // the token alone is no credential: it has to be submitted by the user who took the lock
        $this->assertIsProblemResponse($this->putWebDav(self::OTHER, $uri, 'changed', $this->ifHeader($lockToken)), 423);
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'changed', $this->ifHeader($lockToken))->getStatusCode());
        $this->assertFileContent(self::OWNER, $fileId, 'changed');

        // reading is never blocked
        $this->assertSame(200, $this->runRequest('GET', $uri, self::OTHER)->getStatusCode());
    }

    public function testLockedFileCanNotBeDeletedWithoutTheToken(): void
    {
        [, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        $this->assertIsProblemResponse($this->runDeleteRequest($uri, self::OWNER), 423);
        $this->assertElementExists(self::OWNER, $fileId);

        $this->assertSame(204, $this->runRequest('DELETE', $uri, self::OWNER, headers: $this->ifHeader($lockToken))->getStatusCode());
        $this->assertElementDoesNotExist(self::OWNER, $fileId);
    }

    public function testProppatchOfLockedFileNeedsTheToken(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));
        $body = '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:"><D:remove><D:prop><X:a xmlns:X="urn:x"/></D:prop></D:remove></D:propertyupdate>';

        $this->assertIsProblemResponse($this->runUploadRequest('PROPPATCH', $uri, $body, self::OWNER), 423);
        $this->assertSame(207, $this->runUploadRequest('PROPPATCH', $uri, $body, self::OWNER, $this->ifHeader($lockToken))->getStatusCode());
    }

    public function testExclusiveLockConflicts(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $this->getLockToken($this->lock($uri));

        $this->assertIsProblemResponse($this->lock($uri), 423);
        $this->assertIsProblemResponse($this->lock($uri, self::OTHER), 423);
        $this->assertIsProblemResponse($this->lock($uri, self::OTHER, 'shared'), 423);
    }

    public function testSharedLocksCanBeHeldByManyUsers(): void
    {
        [, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $ownerLock = $this->getLockToken($this->lock($uri, self::OWNER, 'shared'));
        $otherLock = $this->getLockToken($this->lock($uri, self::OTHER, 'shared'));
        $this->assertIsProblemResponse($this->lock($uri, self::ADMIN), 423);

        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'x'), 423);
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'by owner', $this->ifHeader($ownerLock))->getStatusCode());
        $this->assertSame(204, $this->putWebDav(self::OTHER, $uri, 'by other', $this->ifHeader($otherLock))->getStatusCode());
        $this->assertFileContent(self::OWNER, $fileId, 'by other');
        $xpath = $this->propfindXpath($uri, self::OWNER);
        $this->assertSame(2, $xpath->query('//D:lockdiscovery/D:activelock')->length);
        // the token of the lock of someone else is not shown
        $this->assertSame(1, $xpath->query('//D:lockdiscovery/D:activelock/D:locktoken')->length);
    }

    public function testPropfindShowsLocks(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        $xpath = $this->propfindXpath($uri, self::OWNER);
        $this->assertSame(1, $xpath->query('//D:supportedlock/D:lockentry/D:lockscope/D:exclusive')->length);
        $this->assertSame(1, $xpath->query('//D:supportedlock/D:lockentry/D:lockscope/D:shared')->length);
        $this->assertSame($lockToken, $xpath->evaluate('string(//D:lockdiscovery/D:activelock/D:locktoken/D:href)'));
        $this->assertSame('test client', $xpath->evaluate('string(//D:lockdiscovery/D:activelock/D:owner)'));

        // other users see that there is a lock, but not its secret
        $xpath = $this->propfindXpath($uri, self::OTHER);
        $this->assertSame(1, $xpath->query('//D:lockdiscovery/D:activelock')->length);
        $this->assertSame(0, $xpath->query('//D:lockdiscovery/D:activelock/D:locktoken')->length);

        // users who may remove every lock need the token to do so
        $xpath = $this->propfindXpath($uri, self::ADMIN);
        $this->assertSame($lockToken, $xpath->evaluate('string(//D:lockdiscovery/D:activelock/D:locktoken/D:href)'));
    }

    public function testLockedFilesInFolderListing(): void
    {
        [$folderId, , $uri] = $this->createFileInRoot('a.txt');
        $this->getLockToken($this->lock($uri));

        $xpath = $this->propfindXpath('/webdav/'.$folderId.'/', self::OWNER, '1');
        $this->assertSame(1, $xpath->query('//D:response[2]//D:lockdiscovery/D:activelock')->length);
        $this->assertSame(0, $xpath->query('//D:response[1]//D:lockdiscovery/D:activelock')->length);
    }

    public function testUnlock(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        $response = $this->unlock($uri, $lockToken);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(204, $this->putWebDav(self::OTHER, $uri, 'free')->getStatusCode());
        $this->assertSame(0, $this->propfindXpath($uri, self::OWNER)->query('//D:lockdiscovery/D:activelock')->length);
        // the lock is gone
        $this->assertSame(409, $this->unlock($uri, $lockToken)->getStatusCode());
    }

    public function testUnlockNeedsTheLockToken(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $this->getLockToken($this->lock($uri));

        $this->assertIsProblemResponse($this->runRequest('UNLOCK', $uri, self::OWNER), 400);
        $this->assertIsProblemResponse($this->runRequest('UNLOCK', $uri, self::OWNER, headers: ['Lock-Token' => 'opaquelocktoken:no-brackets']), 400);
        $this->assertIsProblemResponse($this->unlock($uri, 'opaquelocktoken:00000000-0000-4000-8000-000000000000'), 409);
    }

    public function testOnlyTheOwnerOrAnAdminCanUnlock(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        // the token of the other user claims the capability, but the user has no role which holds it
        $this->assertIsProblemResponse($this->unlock($uri, $lockToken, self::OTHER), 403);
        $this->assertIsProblemResponse($this->unlock($uri, $lockToken, self::READER), 403);
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'x'), 423);

        $this->assertSame(204, $this->unlock($uri, $lockToken, self::ADMIN)->getStatusCode());
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'x')->getStatusCode());
    }

    public function testLockExpires(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $this->getLockToken($this->lock($uri, headers: ['Timeout' => 'Second-2']));
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'x'), 423);

        sleep(3);

        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'x')->getStatusCode());
        $this->assertSame(0, $this->propfindXpath($uri, self::OWNER)->query('//D:lockdiscovery/D:activelock')->length);
    }

    public function testShortLockDoesNotShortenALongerLockOfTheSameElement(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-short-'.bin2hex(random_bytes(4)));
        $this->createChildWithFile(self::OWNER, $folderId, 'File', 'a.txt', 'content');
        $uri = '/webdav/'.$folderId.'/';
        $fileUri = $this->webDavPath($folderId, 'a.txt');
        $longToken = $this->getLockToken($this->lock($uri, scope: 'shared', headers: ['Timeout' => 'Second-600']));
        $this->getLockToken($this->lock($uri, scope: 'shared', headers: ['Timeout' => 'Second-1']));

        sleep(2);

        // the short lock is gone, the long one still protects the folder and the files below
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $fileUri, 'x'), 423);
        $this->assertIsProblemResponse($this->runRequest('DELETE', $fileUri, self::OWNER), 423);
        $this->assertSame(204, $this->putWebDav(self::OWNER, $fileUri, 'x', $this->ifHeader($longToken))->getStatusCode());
    }

    public function testRefreshLock(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri, headers: ['Timeout' => 'Second-5']));

        $response = $this->runRequest('LOCK', $uri, self::OWNER, headers: array_merge(['Timeout' => 'Second-600'], $this->ifHeader($lockToken)));

        $this->assertSame(200, $response->getStatusCode());
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getBody()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('D', 'DAV:');
        $this->assertMatchesRegularExpression('/^Second-(599|600)$/', $xpath->evaluate('string(//D:activelock/D:timeout)'));
        $this->assertSame($lockToken, $xpath->evaluate('string(//D:activelock/D:locktoken/D:href)'));

        // refreshing needs the token of the lock, of the same user
        $this->assertIsProblemResponse($this->runRequest('LOCK', $uri, self::OWNER), 412);
        $this->assertIsProblemResponse($this->runRequest('LOCK', $uri, self::OTHER, headers: $this->ifHeader($lockToken)), 412);
    }

    public function testTimeoutIsLimited(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');

        $response = $this->lock($uri, headers: ['Timeout' => 'Second-999999']);

        $this->getLockToken($response);
        $this->assertStringContainsString('Second-3600', (string) $response->getBody());
    }

    public function testLockOnNewPathCreatesEmptyFile(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-new');
        $uri = $this->webDavPath($folderId, 'new.txt');

        $response = $this->lock($uri);

        $this->assertSame(201, $response->getStatusCode());
        $lockToken = $this->getLockToken($response);
        $childIds = $this->getChildIds(self::OWNER, $folderId);
        $this->assertCount(1, $childIds);
        $this->assertFileContent(self::OWNER, $childIds[0], '');
        // the client writes the content and unlocks, like it would after a regular lock
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'hello'), 423);
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'hello', $this->ifHeader($lockToken))->getStatusCode());
        $this->assertFileContent(self::OWNER, $childIds[0], 'hello');
        $this->assertSame(204, $this->unlock($uri, $lockToken)->getStatusCode());
    }

    public function testLockOnNewPathNeedsAnExistingParent(): void
    {
        $this->assertIsProblemResponse($this->lock($this->webDavPath(self::ROOT, 'missing', 'new.txt')), 409);
    }

    public function testLockedFolderProtectsItsMembers(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-folder');
        $fileId = $this->createChildWithFile(self::OWNER, $folderId, 'File', 'a.txt', 'content');
        $uri = '/webdav/'.$folderId.'/';
        $lockToken = $this->getLockToken($this->lock($uri, headers: ['Depth' => '0']));

        // new members and removed members change the folder
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $this->webDavPath($folderId, 'new.txt'), 'x'), 423);
        $this->assertIsProblemResponse($this->runRequest('MKCOL', $this->webDavPath($folderId, 'sub'), self::OWNER), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest($this->webDavPath($folderId, 'a.txt'), self::OWNER), 423);
        $this->assertIsProblemResponse($this->lock($this->webDavPath($folderId, 'locknull.txt')), 423);
        $this->assertElementExists(self::OWNER, $fileId);
        // existing files stay writable: the lock has depth 0
        $this->assertSame(204, $this->putWebDav(self::OWNER, $this->webDavPath($folderId, 'a.txt'), 'changed')->getStatusCode());

        $this->assertIsCreatedResponse($this->runRequest('MKCOL', $this->webDavPath($folderId, 'sub'), self::OWNER, headers: $this->ifHeader($lockToken)), true);
        $this->assertSame(204, $this->runRequest('DELETE', $this->webDavPath($folderId, 'a.txt'), self::OWNER, headers: $this->ifHeader($lockToken))->getStatusCode());
    }

    public function testFoldersAreLockedWithDepthInfinityByDefault(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-depth-'.bin2hex(random_bytes(4)));
        $uri = '/webdav/'.$folderId.'/';

        foreach ([[], ['Depth' => 'infinity']] as $headers) {
            $response = $this->lock($uri, headers: $headers);
            $this->assertStringContainsString('<D:depth>infinity</D:depth>', (string) $response->getBody());
            $this->assertSame(204, $this->unlock($uri, $this->getLockToken($response))->getStatusCode());
        }
        $response = $this->lock($uri, headers: ['Depth' => '0']);
        $this->assertStringContainsString('<D:depth>0</D:depth>', (string) $response->getBody());
        $this->assertIsProblemResponse($this->lock($uri, headers: ['Depth' => '1']), 400);
    }

    public function testFolderListingShowsLocksOfOtherOwners(): void
    {
        $lockedId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-owner-'.bin2hex(random_bytes(4)));
        $listedId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-listed-'.bin2hex(random_bytes(4)));
        $fileId = $this->createChildWithFile(self::OWNER, $lockedId, 'File', 'a.txt', 'content');
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::OWNER, ['type' => 'OWNS', 'start' => $listedId, 'end' => $fileId]));
        $lockToken = $this->getLockToken($this->lock('/webdav/'.$lockedId.'/'));

        $xpath = $this->propfindXpath('/webdav/'.$listedId.'/', self::OWNER, '1');
        $this->assertSame($lockToken, $xpath->evaluate('string(//D:response[2]//D:activelock/D:locktoken/D:href)'));
        $this->assertSame(0, $xpath->query('//D:response[1]//D:lockdiscovery/D:activelock')->length);
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $this->webDavPath($listedId, 'a.txt'), 'x'), 423);
    }

    public function testInfiniteLockProtectsEverythingBelow(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-tree-'.bin2hex(random_bytes(4)));
        $subId = $this->createChild(self::OWNER, $folderId, 'Folder', 'sub');
        $fileId = $this->createChildWithFile(self::OWNER, $subId, 'File', 'a.txt', 'content');
        $uri = '/webdav/'.$folderId.'/';
        $fileUri = $this->webDavPath($folderId, 'sub', 'a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));

        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $fileUri, 'x'), 423);
        $this->assertIsProblemResponse($this->sendFile(self::OWNER, 'PUT', $fileId, 'x'), 423);
        $this->assertIsProblemResponse($this->runRequest('PATCH', sprintf('/%s', $fileId), self::OWNER, ['data' => ['note' => 'x']]), 423);
        $this->assertIsProblemResponse($this->runRequest('MKCOL', $this->webDavPath($folderId, 'sub', 'new'), self::OWNER), 423);
        $this->assertIsProblemResponse($this->lock($fileUri), 423);
        $xpath = $this->propfindXpath($fileUri, self::OWNER);
        $this->assertSame($lockToken, $xpath->evaluate('string(//D:activelock/D:locktoken/D:href)'));
        $this->assertSame($uri, $xpath->evaluate('string(//D:activelock/D:lockroot/D:href)'));

        $this->assertSame(204, $this->putWebDav(self::OWNER, $fileUri, 'changed', $this->ifHeader($lockToken))->getStatusCode());
        // a member is within the scope of the lock: it can be refreshed and removed there
        $this->assertSame(200, $this->runRequest('LOCK', $fileUri, self::OWNER, headers: $this->ifHeader($lockToken))->getStatusCode());
        $this->assertSame(204, $this->unlock($fileUri, $lockToken)->getStatusCode());
        $this->assertSame(204, $this->putWebDav(self::OWNER, $fileUri, 'free')->getStatusCode());
    }

    public function testLocksBelowAFolderCount(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-below-'.bin2hex(random_bytes(4)));
        $subId = $this->createChild(self::OWNER, $folderId, 'Folder', 'sub');
        $this->createChildWithFile(self::OWNER, $subId, 'File', 'a.txt', 'content');
        $lockToken = $this->getLockToken($this->lock($this->webDavPath($folderId, 'sub', 'a.txt')));
        $subUri = $this->webDavPath($folderId, 'sub').'/';

        $this->assertIsProblemResponse($this->lock($subUri), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest($subUri, self::OWNER), 423);
        $this->assertIsProblemResponse($this->runRequest('MOVE', $subUri, self::OWNER, headers: ['Destination' => $this->webDavPath($folderId, 'moved')]), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $subId), self::OWNER), 423);

        // the token of a lock further below has to name its file
        $tagged = ['If' => '<'.$this->webDavPath($folderId, 'sub', 'a.txt').'> (<'.$lockToken.'>)'];
        $this->assertSame(204, $this->runRequest('DELETE', $subUri, self::OWNER, headers: $tagged)->getStatusCode());
    }

    public function testIfHeaderIsACondition(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $etag = $this->runRequest('HEAD', $uri, self::OWNER)->getHeaderLine('ETag');
        $unknown = 'opaquelocktoken:x1234567';

        // neither the token nor the entity tag may be wrong
        foreach (['(<'.$unknown.'>)', '(["wrong"])', '(<DAV:no-lock>)'] as $condition) {
            $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'x', ['If' => $condition]), 412);
        }
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $uri, 'x', ['If' => 'nonsense']), 400);
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'one', ['If' => '(['.$etag.'])'])->getStatusCode());
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'two', ['If' => '(<'.$unknown.'>) (Not <DAV:no-lock>)'])->getStatusCode());
        $lockToken = $this->getLockToken($this->lock($uri));
        $this->assertSame(204, $this->putWebDav(self::OWNER, $uri, 'three', ['If' => '<'.$uri.'> (<'.$lockToken.'>)'])->getStatusCode());
    }

    public function testTokenStaysValidForTheLockedPathAfterAMove(): void
    {
        [$folderId, , $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));
        $ifHeader = $this->ifHeader($lockToken);
        $backup = $this->webDavPath($folderId, 'a.bak');

        // editors move the locked file away and write a new one to its path
        $this->assertSame(201, $this->runRequest('MOVE', $uri, self::OWNER, headers: ['Destination' => $backup] + $ifHeader)->getStatusCode());
        $this->assertSame(201, $this->putWebDav(self::OWNER, $uri, 'new', $ifHeader)->getStatusCode());
        // the lock stayed with the element
        $this->assertIsProblemResponse($this->putWebDav(self::OWNER, $backup, 'x'), 423);
    }

    public function testInvalidBodies(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');
        $bodies = [
            '<D:lockinfo xmlns:D="DAV:"/>',
            '<D:propfind xmlns:D="DAV:"/>',
            '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:both/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>',
            '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:read/></D:locktype></D:lockinfo>',
            'not xml',
            '<!DOCTYPE x [<!ENTITY a "b">]><D:lockinfo xmlns:D="DAV:"/>',
        ];
        foreach ($bodies as $body) {
            $this->assertIsProblemResponse($this->runUploadRequest('LOCK', $uri, $body, self::OWNER), 400);
        }
    }

    public function testAccess(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');

        $this->assertIsProblemResponse($this->lock($uri, self::READER), 403);
        $this->assertIsProblemResponse($this->lock($uri, 'thisTokenDoesNotExist'), 401);
        $this->assertIsProblemResponse($this->lock($this->webDavPath(self::ROOT, 'missing.txt').'/'), 405);
        $this->assertIsProblemResponse($this->runRequest('UNLOCK', $this->webDavPath(self::ROOT, 'missing.txt'), self::OWNER, headers: ['Lock-Token' => '<opaquelocktoken:x1234567>']), 404);
    }

    public function testOptionsAnnounceLocking(): void
    {
        [, , $uri] = $this->createFileInRoot('a.txt');

        $response = $this->runRequest('OPTIONS', $uri, self::OWNER);

        $this->assertSame('1, 2, 3', $response->getHeaderLine('DAV'));
        $this->assertStringContainsString('LOCK', $response->getHeaderLine('Allow'));
        $this->assertStringContainsString('UNLOCK', $response->getHeaderLine('Allow'));
    }

    public function testElementAndFileEndpointsHonorLocks(): void
    {
        [$folderId, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock($uri));
        $this->getLockToken($this->lock('/webdav/'.$folderId.'/', headers: ['Depth' => '0']));

        // the header `If` belongs to WebDAV, the other endpoints ignore it: even the owner of the lock is refused
        foreach ([[], $this->ifHeader($lockToken)] as $headers) {
            $this->assertIsProblemResponse($this->runRequest('PATCH', sprintf('/%s', $fileId), self::OWNER, ['data' => ['note' => 'x']], $headers), 423);
            $this->assertIsProblemResponse($this->sendFile(self::OWNER, 'PUT', $fileId, 'x', $headers), 423);
        }
        $this->assertIsProblemResponse($this->runPutRequest(sprintf('/%s', $fileId), self::OWNER, ['type' => 'File', 'data' => ['name' => 'a.txt']]), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s/file', $fileId), self::OWNER), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $fileId), self::OWNER), 423);
        // a locked folder gets no new children
        $this->assertIsProblemResponse($this->runPostRequest(sprintf('/%s', $folderId), self::OWNER, ['type' => 'Data', 'data' => ['name' => 'child']]), 423);
        $this->assertFileContent(self::OWNER, $fileId, 'content');
        // reading stays possible
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s', $fileId), self::OTHER)->getStatusCode());

        $this->assertSame(204, $this->unlock($uri, $lockToken)->getStatusCode());
        $this->assertSame(204, $this->runRequest('PATCH', sprintf('/%s', $fileId), self::OWNER, ['data' => ['note' => 'x']])->getStatusCode());
    }

    public function testLockedFolderKeepsItsMembersOnTheElementEndpoints(): void
    {
        [$folderId, $fileId] = $this->createFileInRoot('a.txt');
        $lockToken = $this->getLockToken($this->lock('/webdav/'.$folderId.'/', headers: ['Depth' => '0']));
        $related = $this->getBody($this->runGetRequest(sprintf('/%s/related', $fileId), self::OWNER));
        $ownerships = array_values(array_filter($related['relations'], static fn (array $relation): bool => 'OWNS' === $relation['type'] && $relation['end'] === $fileId));
        $this->assertCount(1, $ownerships);

        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $fileId), self::OWNER), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $ownerships[0]['id']), self::OWNER), 423);
        $this->assertElementExists(self::OWNER, $fileId);
        // the lock has depth 0, the member itself can still be changed
        $this->assertSame(204, $this->runRequest('PATCH', sprintf('/%s', $fileId), self::OWNER, ['data' => ['note' => 'x']])->getStatusCode());

        $this->assertSame(204, $this->unlock('/webdav/'.$folderId.'/', $lockToken)->getStatusCode());
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $fileId), self::OWNER));
    }

    public function testLockedFolderGetsNoNewMembersThroughOwnershipRelations(): void
    {
        [$folderId] = $this->createFileInRoot('a.txt');
        $otherId = $this->createChild(self::OWNER, self::ROOT, 'Data', 'lock-member-'.bin2hex(random_bytes(4)));
        $relation = ['type' => 'OWNS', 'start' => $folderId, 'end' => $otherId];
        $lockToken = $this->getLockToken($this->lock('/webdav/'.$folderId.'/', headers: ['Depth' => '0']));

        $this->assertIsProblemResponse($this->runPostRequest('/', self::OWNER, $relation), 423);

        $this->assertSame(204, $this->unlock('/webdav/'.$folderId.'/', $lockToken)->getStatusCode());
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::OWNER, $relation));
    }

    public function testLockOfImplicitElementProtectsItsFile(): void
    {
        $folderId = $this->createChild(self::OWNER, self::ROOT, 'Folder', 'lock-implicit');
        $elementId = $this->createChildWithFile(self::OWNER, $folderId, 'Data', 'implicit.txt', 'content');
        $this->getLockToken($this->lock($this->webDavPath($folderId, 'implicit.txt')));

        $this->assertIsProblemResponse($this->sendFile(self::OWNER, 'PUT', $elementId, 'x'), 423);
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s/file', $elementId), self::OWNER), 423);
        // deleting the element would delete the file
        $this->assertIsProblemResponse($this->runDeleteRequest(sprintf('/%s', $elementId), self::OWNER), 423);
        // the element itself is not part of the file tree
        $this->assertSame(204, $this->runRequest('PATCH', sprintf('/%s', $elementId), self::OWNER, ['data' => ['note' => 'x']])->getStatusCode());
    }

    public function testLockStopsUnfinishedUploads(): void
    {
        [, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $chunk = str_repeat('a', 5 * 1024 * 1024);
        $response = $this->sendFile(self::OWNER, 'PUT', $fileId, $chunk, ['Upload-Complete' => '?0']);
        $this->assertSame(204, $response->getStatusCode());
        $uploadId = $this->getUuidFromLocation($response);

        $this->getLockToken($this->lock($uri));

        $response = $this->runUploadRequest('PATCH', sprintf('/upload/%s', $uploadId), 'end', self::OWNER, [
            'Content-Type' => 'application/partial-upload',
            'Upload-Offset' => (string) strlen($chunk),
            'Upload-Complete' => '?1',
        ]);
        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertFileContent(self::OWNER, $fileId, 'content');
    }

    public function testLocksDoNotRevealElementsWithoutAccess(): void
    {
        [, $fileId, $uri] = $this->createFileInRoot('a.txt');
        $this->getLockToken($this->lock($uri));

        // the reader may read the file, so it is 403, not 423; the lock is only checked after the access
        $this->assertIsProblemResponse($this->runPatchRequest(sprintf('/%s', $fileId), self::READER, ['data' => ['note' => 'x']]), 403);
        $this->assertIsProblemResponse($this->putWebDav(self::READER, $uri, 'x'), 403);
    }
}
