<?php

declare(strict_types=1);

namespace App\Command;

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
 * The CLI is the root of trust: it does not need the capability `role.assign`, and its assignments are issued as `cli`.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'user:role:add', description: 'Assigns a role to a user.')]
class UserRoleAddCommand extends Command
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
        $this->addArgument('role', InputArgument::REQUIRED, 'Name of the role, which must be defined in the instance configuration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('User Role Add');

        $role = $this->getStringArgument($input, 'role');
        try {
            $userId = $this->userLookupService->findUserId($this->getStringArgument($input, 'user'));
            $this->userRoleService->assignRole($userId, $role, RoleAssignment::ISSUER_CLI);
        } catch (RuntimeException $exception) {
            $io->finalMessage($exception->getMessage());

            return Command::FAILURE;
        } catch (ProblemJsonException $exception) {
            $io->finalMessage(sprintf('Unable to assign role: %s', $exception->getDetail()));

            return Command::FAILURE;
        }

        $io->finalMessage(sprintf("Assigned role '<info>%s</info>' to user <info>%s</info>.", $role, $userId->toString()));

        return Command::SUCCESS;
    }
}
