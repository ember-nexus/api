<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\Token;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class TokenRevokeTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testTokenRevokeHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console token:revoke --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/token-revoke-help.html', $commandOutput);
    }

    public function testTokenRevoke(): void
    {
        // needs the tokens of the reference dataset and no others, i.e. it has to run before any test creates tokens
        $this->ensureReferenceDatasetIsLoaded();
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console token:revoke -f --ansi | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/token-revoke.html',
            $commandOutput,
            [
                'Found user with identifier',
                'Successfully revoked new token:',
                'localhost.dev',
                'User identifier',
            ]
        );
    }
}
