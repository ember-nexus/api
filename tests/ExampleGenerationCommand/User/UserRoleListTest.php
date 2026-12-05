<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand\User;

use App\Tests\ExampleGenerationCommand\BaseCommandTestCase;

class UserRoleListTest extends BaseCommandTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    /**
     * Shared by the user role tests, which build on each other instead of resetting the database in between: the
     * creation fails silently if the user exists already, and assigning a role again replaces the earlier assignment,
     * so the user never has more than one assignment of the role 'admin'.
     */
    private const string EMAIL = 'user-role-command-test@localhost.dev';

    public function testUserRoleListHelp(): void
    {
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:list --ansi --help | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion()
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(self::PATH_TO_ROOT, 'tests/Recordings/commands/assets/user-role-list-help.html', $commandOutput);
    }

    public function testUserRoleList(): void
    {
        \Safe\exec(sprintf('APP_ENV=prod php bin/console user:create %s 1234', self::EMAIL));
        \Safe\exec(sprintf('APP_ENV=prod php bin/console user:role:add %s admin', self::EMAIL));
        $commandOutput = $this->runCommand(sprintf(
            'APP_ENV=prod VERSION=%s php bin/console user:role:list %s --ansi | aha -s --black --css "./cli-style.css"',
            $this->getCurrentVersion(),
            self::EMAIL
        ));
        $this->assertCommandOutputIsIdenticalToDocumentedCommandOutput(
            self::PATH_TO_ROOT,
            'tests/Recordings/commands/assets/user-role-list.html',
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
