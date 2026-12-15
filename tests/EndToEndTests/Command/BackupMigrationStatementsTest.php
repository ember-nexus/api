<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Command;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Backups contain no statements of migrations: they are planned again when the backup is loaded.
 */
#[Group('command')]
class BackupMigrationStatementsTest extends BaseCronTestCase
{
    private const string ADMIN_EMAIL = 'admin@roles.user.endpoint.localhost.dev';

    private string $backupName = '';

    protected function tearDown(): void
    {
        if ('' !== $this->backupName) {
            $path = __DIR__.'/../../../var/backup/'.$this->backupName;
            if (is_dir($path)) {
                exec('rm -rf '.escapeshellarg($path));
            }
        }
        parent::tearDown();
    }

    public function testBackupCreateKeepsTheStepsOfMigrationsWithoutTheirStatements(): void
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::ADMIN_EMAIL,
            'password' => '1234',
            'capabilities' => ['schema.manage'],
        ]);
        $this->assertSame(201, $response->getStatusCode());
        $token = $this->getBody($response)['token'];
        $type = 'Bak'.bin2hex(random_bytes(5));
        $this->assertSame(201, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'partial', 'properties' => ['year' => ['type' => 'integer', 'index' => 'exact']]])->getStatusCode());
        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));
        $live = $this->getBody($this->runGetRequest('/migration/'.$id, $token))['data']['_steps'];
        $this->assertArrayHasKey('statement', $live[0], 'the live migration keeps its statements');

        $this->backupName = 'migration-statements-test-'.bin2hex(random_bytes(4));
        [$exitCode, $output] = $this->runConsoleCommand('backup:create --no-files '.$this->backupName);
        $this->assertSame(0, $exitCode, $output);

        $found = false;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../../var/backup/'.$this->backupName, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            // one element per line in .ndjson files, one element per .json file
            $contents = match ($file->getExtension()) {
                'ndjson' => explode("\n", trim(\Safe\file_get_contents($file->getPathname()))),
                'json' => [\Safe\file_get_contents($file->getPathname())],
                default => [],
            };
            foreach ($contents as $content) {
                $data = json_decode($content, true);
                if (!is_array($data) || 'Migration' !== ($data['type'] ?? null) || $id !== ($data['id'] ?? null)) {
                    continue;
                }
                $found = true;
                $this->assertNotEmpty($data['data']['_steps']);
                foreach ($data['data']['_steps'] as $step) {
                    $this->assertArrayNotHasKey('statement', $step);
                    $this->assertArrayHasKey('description', $step);
                    $this->assertSame('pending', $step['status']);
                }
            }
        }
        $this->assertTrue($found, 'the migration is part of the backup');
    }
}
