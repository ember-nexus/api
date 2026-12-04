<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Other;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;
use App\Tests\MetaTests\Recordings\PublicConfigurationReferenceTest;

class ConfigDumpReferenceEmberNexusTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testConfigDumpReferenceEmberNexusHelp(): void
    {
        $commandOutput = $this->runCommand(
            'APP_ENV=dev php bin/console config:dump-reference ember_nexus'
        );

        $commandOutput = $this->replaceStartingSpaces($commandOutput);
        $commandOutput = \Safe\preg_replace('/: +/', ': ', $commandOutput);

        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/example/default-parameters.yaml', $commandOutput);
        // the copy which the documentation offers for download, kept identical by FIX_COMMAND_OUTPUT as well, see
        // PublicConfigurationReferenceTest
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, PublicConfigurationReferenceTest::PUBLIC_COPY, $commandOutput);
    }

    public function replaceStartingSpaces(string $inputString): string
    {
        return preg_replace_callback(
            '/^( +)/m',
            fn ($matches) => str_repeat(' ', (int) floor(strlen($matches[0]) / 2)),
            $inputString
        );
    }
}
