<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Worker;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class WorkerRunTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testWorkerRunHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console worker:run --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/worker-run-help.html', $commandOutput);
    }

    public function testWorkerRun(): void
    {
        $this->ensureReferenceDatasetIsLoaded();
        // no worker is defined on a fresh instance, the example shows the answer for an unknown worker
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console worker:run thumbnails --all --ansi 2>&1 | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/worker-run.html',
            $commandOutput
        );
    }
}
