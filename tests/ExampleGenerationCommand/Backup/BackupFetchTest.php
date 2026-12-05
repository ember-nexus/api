<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Backup;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class BackupFetchTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testBackupFetchHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console backup:fetch --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/backup-fetch-help.html',
            $commandOutput,
            [
            ]
        );
    }

    public function testBackupFetch(): void
    {
        // backup:fetch refuses to overwrite an existing backup; another test may have fetched it already
        $this->runCommand('rm -rf var/backup/reference-dataset');
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console backup:fetch --ansi reference-dataset https://github.com/ember-nexus/reference-dataset/archive/refs/tags/%s.zip | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion(),
            $this->getReferenceDatasetVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/backup-fetch.html',
            $commandOutput,
            [
                ' [',
            ]
        );
    }
}
