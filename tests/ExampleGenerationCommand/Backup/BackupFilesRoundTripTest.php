<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Backup;

/**
 * See {@see BackupFilesTestCase}.
 */
class BackupFilesRoundTripTest extends BackupFilesTestCase
{
    private const string ROUND_TRIP_BACKUP = 'files-round-trip-test';
    private const string EXTENSIONLESS_ROUND_TRIP_BACKUP = 'files-extensionless-test';
    /**
     * Elements of the scenario `general.extensionlessFile` of the reference dataset, their `file.extension` is an
     * empty string, so their files are stored without any extension (and without trailing dot).
     */
    private const array EXTENSIONLESS_FILE_IDS = [
        '02IiNr0GOoKiPMLcFOsyAbejVoE9EBqhFIPxp', // node
        '02IiNr0GOoKiPMMDUxltnzxUycfjfbdOheKXI', // relation
    ];

    protected function getCreatedBackups(): array
    {
        return [self::ROUND_TRIP_BACKUP, self::EXTENSIONLESS_ROUND_TRIP_BACKUP];
    }

    public function testBackupCreateAndLoadRoundTripIncludesFiles(): void
    {
        $this->ensureReferenceDatasetIsLoaded();

        $createOutput = $this->runCommand(sprintf('php bin/console backup:create --no-ansi %s', self::ROUND_TRIP_BACKUP));
        $fileCount = $this->getFileCountFromCreateOutput($createOutput);
        $this->assertGreaterThan(0, $fileCount);

        $this->runCommand('php bin/console database:drop -f');
        $loadOutput = $this->runCommand(sprintf('php bin/console backup:load --no-ansi %s', self::ROUND_TRIP_BACKUP));

        $this->assertStringContainsString(sprintf('Loaded %d files.', $fileCount), $loadOutput);
        $this->assertStringNotContainsString('could not be loaded', $loadOutput);

        // the relation with a file (not only nodes) has to be part of the backup and has to be restored
        $this->assertFileExists(
            self::BACKUP_DIRECTORY.self::ROUND_TRIP_BACKUP.'/file/'.self::REFERENCE_DATASET_RELATION_WITH_FILE_ID.'.txt',
            'The file of a relation must be exported by backup:create.'
        );
        $this->assertTrue(
            $this->isFileInStorage(self::REFERENCE_DATASET_RELATION_WITH_FILE_ID),
            'The file of a relation must be restored into the storage bucket by backup:load.'
        );
    }

    public function testBackupCreateAndLoadRoundTripIncludesFilesWithoutExtension(): void
    {
        foreach (self::EXTENSIONLESS_FILE_IDS as $fileId) {
            if (!is_file(self::BACKUP_DIRECTORY.'reference-dataset/file/general/extensionlessFile/'.$fileId)) {
                $this->markTestSkipped('The used reference dataset does not contain the scenario general.extensionlessFile yet.');
            }
        }

        $this->ensureReferenceDatasetIsLoaded();
        $createOutput = $this->runCommand(sprintf('php bin/console backup:create --no-ansi %s', self::EXTENSIONLESS_ROUND_TRIP_BACKUP));
        $fileCount = $this->getFileCountFromCreateOutput($createOutput);

        foreach (self::EXTENSIONLESS_FILE_IDS as $fileId) {
            $this->assertFileExists(
                self::BACKUP_DIRECTORY.self::EXTENSIONLESS_ROUND_TRIP_BACKUP.'/file/'.$fileId,
                'Files without extension must be exported without trailing dot.'
            );
        }

        $this->runCommand('php bin/console database:drop -f');
        $loadOutput = $this->runCommand(sprintf('php bin/console backup:load --no-ansi %s', self::EXTENSIONLESS_ROUND_TRIP_BACKUP));
        $this->assertStringContainsString(sprintf('Loaded %d files.', $fileCount), $loadOutput);
        $this->assertStringNotContainsString('could not be loaded', $loadOutput);

        foreach (self::EXTENSIONLESS_FILE_IDS as $fileId) {
            $this->assertTrue($this->isFileInStorage($fileId), 'Files without extension must be restored into the storage bucket.');
            $this->assertFalse($this->isFileInStorageWithTrailingDot($fileId), 'Storage keys of files without extension must not end with a dot.');
        }
    }

    private function isFileInStorageWithTrailingDot(string $elementId): bool
    {
        $s3Client = $this->createS3ClientForAssertions();
        foreach ($s3Client->listObjectsV2(['Bucket' => 'api-storage']) as $object) {
            if (str_contains((string) $object->getKey(), $elementId) && str_ends_with((string) $object->getKey(), '.')) {
                return true;
            }
        }

        return false;
    }
}
