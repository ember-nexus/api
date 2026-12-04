<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\User;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class UserRoleAddTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    /**
     * Shared by the user role tests, which build on each other instead of resetting the database in between: the
     * creation fails silently if the user exists already, and assigning a role again replaces the earlier assignment,
     * so the user never has more than one assignment of the role 'admin'.
     */
    private const string EMAIL = 'user-role-command-test@localhost.dev';

    public function testUserRoleAddHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:add --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/user-role-add-help.html', $commandOutput);
    }

    public function testUserRoleAdd(): void
    {
        \Safe\exec(sprintf('APP_ENV=prod php bin/console user:create %s 1234', self::EMAIL));
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:add %s admin --ansi | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion(),
            self::EMAIL
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/user-role-add.html',
            $commandOutput,
            [
                self::EMAIL,
                'has 1 role',
                'Assigned',
                'cli',
                'Removed',
                'Role ',
            ]
        );
    }
}
