<?php

declare(strict_types=1);

namespace App\EventSystem\Kernel\EventListener;

use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Warns when default roles of the registration contain the wildcard or role.assign: everyone who registers would then
 * receive admin rights, even though tokens still need the capabilities to be named explicitly.
 *
 * The container runs cache:warmup when it starts, so the warning is part of the boot output. It is written to the
 * console directly instead of the logger, as the production logger only forwards warnings once an error occurs.
 */
class PrivilegedRegisterDefaultRolesWarningEventListener
{
    private const array COMMANDS = ['cache:warmup', 'cache:clear'];

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    #[AsEventListener(ConsoleEvents::COMMAND)]
    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        if (!in_array($event->getCommand()?->getName(), self::COMMANDS, true)) {
            return;
        }
        $privilegedRoles = $this->emberNexusConfiguration->getPrivilegedRegisterDefaultRoles();
        if ([] === $privilegedRoles) {
            return;
        }
        $message = sprintf(
            "Warning: the default roles of the registration (register.defaultRoles) contain '%s' or '%s': %s. Everyone who registers receives admin rights.",
            EmberNexusConfiguration::CAPABILITY_WILDCARD,
            EmberNexusConfiguration::CAPABILITY_ROLE_ASSIGN,
            implode(', ', $privilegedRoles)
        );
        $output = $event->getOutput();
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }
        $output->writeln(sprintf('<comment>%s</comment>', $message));
    }
}
