<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use PHPUnit\Framework\Attributes\Group;

/**
 * `DELETE` of a WebDAV folder deletes the folder itself, its content is deleted by `cron:delete-descendants`.
 */
#[Group('test')]
#[Group('command')]
class CronDeleteDescendantsTest extends BaseCronTestCase
{
    private const string WEBDAV_TOKEN = 'secret-token:WebDavDeleteScenarioAa';
    private const string ROOT = '02IiNr0FNRCkxvIMwZHCmqF9S5MeOQPQYVTdT';

    public function testContentOfDeletedFolderIsDeleted(): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/folder/', self::ROOT), self::WEBDAV_TOKEN));
        $this->assertStatus(404, '02IiNr0FNRCkxyPGbkp3yusXnpxhb4zlgCMfn');

        $this->runDeletion();

        // checked in the graph: the API answers 404 for every element without owner, whether it exists or not.
        // Explicit and implicit elements, and elements which are not visible in WebDAV, all lost their owner
        foreach ([
            '02IiNr0FNRCkxzRQJkXKaVWjyXTNUO4znixA7',
            '02IiNr0FNRCky2YW0Lm0bPT9iWaaxS9owixI2',
            '02IiNr0FNRCky3asaRPXUd90zNwtii7UsoCh8',
            '02IiNr0FNRCky0T89CYUFVJlSPf0r9Cg9cL6Z',
            '02IiNr0FNRCky1UqyzBrACOgtuSNF0RnEJ0FR',
        ] as $id) {
            $this->assertNodeCount(0, $id);
            $this->assertFileDoesNotExistInStorage($id);
        }
        // a file which is also owned by another folder stays
        $this->assertStatus(200, '02IiNr0FNRCky5eJJSAFcwd60zMODx8Iufz6O');
        $this->assertFileExistsInStorage('02IiNr0FNRCky5eJJSAFcwd60zMODx8Iufz6O');
    }

    public function testElementsWhichAreNotVisibleInWebDavAreDeletedRecursively(): void
    {
        $folderId = $this->createChild(self::ROOT, 'Folder', 'invisible-content');
        $dataId = $this->createChild($folderId, 'Data', 'no file anywhere');
        $nestedDataId = $this->createChild($dataId, 'Data', 'nested');
        $fileId = $this->createChild(self::ROOT, 'File', 'file-with-child.txt');
        $childOfFileId = $this->createChild($fileId, 'Data', 'child of a file');

        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/invisible-content/', self::ROOT), self::WEBDAV_TOKEN));
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/file-with-child.txt', self::ROOT), self::WEBDAV_TOKEN));

        $this->runDeletion();

        foreach ([$folderId, $dataId, $nestedDataId, $fileId, $childOfFileId] as $id) {
            $this->assertNodeCount(0, $id);
        }
    }

    public function testDeleteImplicitFolder(): void
    {
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/webdav/%s/implicit-folder', self::ROOT), self::WEBDAV_TOKEN));

        $this->runDeletion();

        $this->assertStatus(200, '02IiNr0FNRCky7DHwHX9t4Zx6b234K9iJ9ASS');
        $this->assertStatus(404, '02IiNr0FNRCky8FRaS0X2FC7lOenWURADL83t');
    }

    private function createChild(string $parentId, string $type, string $name): string
    {
        $response = $this->runPostRequest(sprintf('/%s', $parentId), self::WEBDAV_TOKEN, ['type' => $type, 'data' => ['name' => $name]]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    private function assertNodeCount(int $count, string $id): void
    {
        $result = $this->getCypherClient()->run('MATCH (n {id: $id}) RETURN count(n) AS count', ['id' => $id]);
        $this->assertSame($count, $result->first()->get('count'), $id);
    }

    private function assertStatus(int $status, string $id): void
    {
        $this->assertSame($status, $this->runRequest('GET', sprintf('/%s', $id), self::WEBDAV_TOKEN)->getStatusCode(), $id);
    }

    private function runDeletion(): void
    {
        [$exitCode, $output] = $this->runConsoleCommand('cron:delete-descendants --drain');
        $this->assertSame(0, $exitCode, $output);
    }
}
