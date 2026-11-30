<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\Client404NotFoundException;
use App\Exception\ProblemJsonException;
use App\Service\UserLookupService;
use App\Service\UserRoleService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\RoleAssignment;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Removes all assignments of the role, whoever issued them. The CLI is the recovery path if no admin remains, so it
 * is not limited by the capabilities of the role.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'user:role:remove', description: 'Removes a role from a user.')]
class UserRoleRemoveCommand extends Command
{
    use CommandInputTrait;

    public function __construct(
        private UserLookupService $userLookupService,
        private UserRoleService $userRoleService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('user', InputArgument::REQUIRED, 'Unique identifier of the user or the user\'s UUID');
        $this->addArgument('role', InputArgument::REQUIRED, 'Name of the role; all assignments of the role are removed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('User Role Remove');

        $role = $this->getStringArgument($input, 'role');
        try {
            $userId = $this->userLookupService->findUserId($this->getStringArgument($input, 'user'));
            $removed = $this->userRoleService->removeRole($userId, $role, RoleAssignment::ISSUER_CLI);
        } catch (RuntimeException $exception) {
            $io->finalMessage($exception->getMessage());

            return Command::FAILURE;
        } catch (Client404NotFoundException) {
            $io->finalMessage(sprintf("The user does not exist or does not have the role '%s'.", $role));

            return Command::FAILURE;
        } catch (ProblemJsonException $exception) {
            $io->finalMessage(sprintf('Unable to remove role: %s', $exception->getDetail()));

            return Command::FAILURE;
        }

        $io->finalMessage(sprintf("Removed %d assignment(s) of role '<info>%s</info>' from user <info>%s</info>.", $removed, $role, $userId->toString()));

        return Command::SUCCESS;
    }
}
