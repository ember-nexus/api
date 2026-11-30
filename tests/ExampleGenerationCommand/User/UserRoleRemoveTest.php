<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\User;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class UserRoleRemoveTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string EMAIL = 'user-role-command-test@localhost.dev';

    public function testUserRoleRemoveHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:remove --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/user-role-remove-help.html', $commandOutput);
    }

    public function testUserRoleRemove(): void
    {
        \Safe\exec('APP_ENV=prod php bin/console database:drop -f');
        \Safe\exec('APP_ENV=prod php bin/console backup:load reference-dataset');
        \Safe\exec(sprintf('APP_ENV=prod php bin/console user:create %s 1234', self::EMAIL));
        \Safe\exec(sprintf('APP_ENV=prod php bin/console user:role:add %s admin', self::EMAIL));
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:remove %s admin --ansi | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion(),
            self::EMAIL
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/user-role-remove.html',
            $commandOutput,
            [
                'user-role-command-test@localhost.dev',
                'has 1 role',
                'Assigned',
                'cli',
                'Removed',
                'Role ',
            ]
        );
    }
}
