<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Backup;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

/**
 * Checks the file handling of `backup:create` and `backup:load` against the real database and S3 storage; skip
 * decisions, size limits and error isolation are covered by unit tests instead.
 *
 * Each test needs data equivalent to the reference dataset. It is only loaded if it is not loaded already, see
 * {@see BaseCommandTestCase::ensureReferenceDatasetIsLoaded()}: the backups the tests create from it and load again are
 * equivalent (element ids survive the export/import), so the next test can build on them. The tests are split in two
 * classes, each one runs in another part of the command example generation, as every test loads backups for minutes.
 */
abstract class BackupFilesTestCase extends BaseCommandTestCase
{
    protected const string BACKUP_DIRECTORY = __DIR__.'/../../../var/backup/';

    /**
     * @return string[] names of the backups the test class creates, deleted after each test
     */
    abstract protected function getCreatedBackups(): array;

    protected function tearDown(): void
    {
        foreach ($this->getCreatedBackups() as $name) {
            $this->runCommand(sprintf('rm -rf %s', escapeshellarg(self::BACKUP_DIRECTORY.$name)));
        }
        // The database is intentionally left as-is (not dropped, not reloaded): the next test builds on it.
    }

    protected function getFileCountFromCreateOutput(string $output): int
    {
        $this->assertSame(1, preg_match('/Successfully backed up (\d+) files\./', $output, $matches), $output);

        return (int) $matches[1];
    }
}
