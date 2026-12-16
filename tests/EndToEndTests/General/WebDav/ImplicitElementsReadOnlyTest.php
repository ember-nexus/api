<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\General\WebDav;

use App\Tests\EndToEndTests\Endpoint\WebDav\BaseWebDavTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs against an instance with `webdav.implicitElements: readOnly`, see configuration-anonymous-readonly-true.yml.
 */
#[Group('anonymous-readonly-true')]
class ImplicitElementsReadOnlyTest extends BaseWebDavTestCase
{
    private const string TOKEN = 'secret-token:WebDavDeleteScenarioAa';
    private const string ROOT = '02IiNr0FNRCkxvIMwZHCmqF9S5MeOQPQYVTdT';

    public function testImplicitElementsAreReadOnly(): void
    {
        $folderId = $this->createChild(self::TOKEN, self::ROOT, 'Folder', 'read-only');
        $implicitFolderId = $this->createChild(self::TOKEN, $folderId, 'Data', 'implicit-folder');
        $childId = $this->createChildWithFile(self::TOKEN, $implicitFolderId, 'File', 'child.txt', 'child');
        $implicitFileId = $this->createChildWithFile(self::TOKEN, $folderId, 'Data', 'implicit.txt', 'implicit');
        $implicitFile = $this->webDavPath($folderId, 'implicit.txt');

        $this->assertSame('implicit', (string) $this->runRequest('GET', $implicitFile, self::TOKEN)->getBody());
        $this->assertIsProblemResponse($this->putWebDav(self::TOKEN, $implicitFile, 'changed'), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest($implicitFile, self::TOKEN), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest($this->webDavPath($folderId, 'implicit-folder'), self::TOKEN), 403);
        // a folder which contains implicit elements can't be deleted either
        $this->assertIsProblemResponse($this->runDeleteRequest($this->webDavPath(self::ROOT, 'read-only'), self::TOKEN), 403);

        // neither moving nor replacing them is allowed
        $move = fn (string $source, string $destination) => $this->runRequest('MOVE', $source, self::TOKEN, headers: ['Destination' => $destination]);
        $this->assertIsProblemResponse($move($implicitFile, $this->webDavPath($folderId, 'renamed.txt')), 403);
        $this->assertIsProblemResponse($move($this->webDavPath($folderId, 'implicit-folder'), $this->webDavPath($folderId, 'renamed')), 403);
        $this->createChildWithFile(self::TOKEN, $folderId, 'File', 'explicit.txt', 'explicit');
        $this->assertIsProblemResponse($move($this->webDavPath($folderId, 'explicit.txt'), $implicitFile), 403);

        // adding children to an implicit folder stays allowed, the element itself does not change
        $this->assertIsCreatedResponse($this->putWebDav(self::TOKEN, $this->webDavPath($folderId, 'implicit-folder', 'new.txt'), 'new'), false);
        $this->assertSame('new', (string) $this->runRequest('GET', $this->webDavPath($folderId, 'implicit-folder', 'new.txt'), self::TOKEN)->getBody());
        $this->assertIsCreatedResponse($this->runRequest('MKCOL', $this->webDavPath($folderId, 'implicit-folder', 'new-folder'), self::TOKEN));

        $this->assertElementExists(self::TOKEN, $folderId);
        $this->assertFileContent(self::TOKEN, $implicitFileId, 'implicit');
        $this->assertFileContent(self::TOKEN, $childId, 'child');

        // explicit files stay writable
        $this->assertIsDeletedResponse($this->runDeleteRequest($this->webDavPath($folderId, 'implicit-folder', 'child.txt'), self::TOKEN));
        $this->assertElementDoesNotExist(self::TOKEN, $childId);
    }
}
