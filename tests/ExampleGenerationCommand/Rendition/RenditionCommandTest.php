<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Rendition;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

/**
 * The reference dataset has no renditions, the examples show the answer of an instance without problems.
 */
class RenditionCommandTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testRenditionCheckHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:check --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-check-help.html', $commandOutput);
    }

    public function testRenditionCheck(): void
    {
        $this->ensureReferenceDatasetIsLoaded();
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:check --ansi 2>&1 | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-check.html', $commandOutput);
    }

    public function testRenditionRegenerateHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:regenerate --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-regenerate-help.html', $commandOutput);
    }

    public function testRenditionRegenerate(): void
    {
        $this->ensureReferenceDatasetIsLoaded();
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:regenerate --stale --ansi 2>&1 | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-regenerate.html', $commandOutput);
    }

    public function testRenditionDeleteHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:delete --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-delete-help.html', $commandOutput);
    }

    public function testRenditionDelete(): void
    {
        $this->ensureReferenceDatasetIsLoaded();
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console rendition:delete --orphaned --ansi 2>&1 | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/rendition-delete.html', $commandOutput);
    }
}
