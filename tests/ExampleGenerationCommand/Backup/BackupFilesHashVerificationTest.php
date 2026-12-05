<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Backup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * See {@see BackupFilesTestCase}.
 */
class BackupFilesHashVerificationTest extends BackupFilesTestCase
{
    private const string TAMPERED_BACKUP = 'files-tampered-test';

    protected function getCreatedBackups(): array
    {
        return [self::TAMPERED_BACKUP];
    }

    public function testBackupLoadSkipsFileWithMismatchingHashUnlessSkipVerify(): void
    {
        $this->ensureReferenceDatasetIsLoaded();
        $createOutput = $this->runCommand(sprintf('php bin/console backup:create --no-ansi %s', self::TAMPERED_BACKUP));
        $fileCount = $this->getFileCountFromCreateOutput($createOutput);
        $this->assertGreaterThan(0, $fileCount);
        $this->tamperWithOneBackupFile(self::TAMPERED_BACKUP);

        $this->runCommand('php bin/console database:drop -f');
        $verifiedOutput = $this->runCommand(sprintf('php bin/console backup:load --no-ansi %s', self::TAMPERED_BACKUP));
        $this->assertStringContainsString(sprintf('Loaded %d files, 1 could not be loaded', $fileCount - 1), $verifiedOutput);
        // the reason of the skipped file is reported as error, not only counted
        $this->assertStringContainsString('[ERROR]', $verifiedOutput);
        $this->assertStringContainsString("File content does not match 'file.hash.sha256'", preg_replace('/\s+/', ' ', $verifiedOutput));
        $this->assertStringContainsString('skipping file:', $verifiedOutput);

        $this->runCommand('php bin/console database:drop -f');
        $unverifiedOutput = $this->runCommand(sprintf('php bin/console backup:load --no-ansi --skip-verify %s', self::TAMPERED_BACKUP));
        $this->assertStringContainsString(sprintf('Loaded %d files.', $fileCount), $unverifiedOutput);
    }

    private function tamperWithOneBackupFile(string $backupName): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::BACKUP_DIRECTORY.$backupName.'/file', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                \Safe\file_put_contents($file->getPathname(), 'tampered', FILE_APPEND);

                return;
            }
        }
        $this->fail('Backup contains no file which could be tampered with.');
    }
}
