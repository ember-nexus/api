<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\Kernel\EventListener;

use App\EventSystem\Kernel\EventListener\PrivilegedRegisterDefaultRolesWarningEventListener;
use EmberNexusBundle\DependencyInjection\Configuration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

#[Small]
#[CoversClass(PrivilegedRegisterDefaultRolesWarningEventListener::class)]
class PrivilegedRegisterDefaultRolesWarningEventListenerTest extends TestCase
{
    /**
     * @param list<string> $defaultRoles
     */
    private function runCommand(string $commandName, array $defaultRoles): string
    {
        $configuration = EmberNexusConfiguration::createFromConfiguration((new Processor())->processConfiguration(new Configuration(), [[
            'roles' => [
                'admin' => ['capabilities' => ['*']],
                'role-manager' => ['capabilities' => ['role.assign']],
                'member' => ['capabilities' => ['index.manage']],
            ],
            'register' => ['defaultRoles' => $defaultRoles],
        ]]));
        $output = new BufferedOutput();
        (new PrivilegedRegisterDefaultRolesWarningEventListener($configuration))->onConsoleCommand(
            new ConsoleCommandEvent(new Command($commandName), new ArrayInput([]), $output)
        );

        return $output->fetch();
    }

    public function testWarnsOnCacheWarmupAboutPrivilegedDefaultRoles(): void
    {
        $output = $this->runCommand('cache:warmup', ['member', 'admin', 'role-manager']);

        $this->assertStringContainsString('register.defaultRoles', $output);
        $this->assertStringContainsString(': admin, role-manager.', $output);
    }

    public function testWarnsOnCacheClear(): void
    {
        $this->assertNotSame('', $this->runCommand('cache:clear', ['admin']));
    }

    public function testDoesNotWarnAboutUnprivilegedDefaultRoles(): void
    {
        $this->assertSame('', $this->runCommand('cache:warmup', ['member']));
    }

    public function testDoesNotWarnOnOtherCommands(): void
    {
        $this->assertSame('', $this->runCommand('cron:expire-tokens', ['admin']));
    }
}
