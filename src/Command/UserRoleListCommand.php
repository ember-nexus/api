<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\Client404NotFoundException;
use App\Service\UserLookupService;
use App\Service\UserRoleService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use DateTimeInterface;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'user:role:list', description: 'Lists the roles which are assigned to a user.')]
class UserRoleListCommand extends Command
{
    use CommandInputTrait;

    public function __construct(
        private UserLookupService $userLookupService,
        private UserRoleService $userRoleService,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('user', InputArgument::REQUIRED, 'Unique identifier of the user or the user\'s UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('User Role List');

        try {
            $userId = $this->userLookupService->findUserId($this->getStringArgument($input, 'user'));
            $this->userRoleService->getUserNodeOrFail($userId);
        } catch (RuntimeException $exception) {
            $io->finalMessage($exception->getMessage());

            return Command::FAILURE;
        } catch (Client404NotFoundException) {
            $io->finalMessage('The user does not exist.');

            return Command::FAILURE;
        }

        $assignments = $this->userRoleService->getAssignments($userId);
        if (0 === count($assignments)) {
            $io->finalMessage(sprintf('User <info>%s</info> does not have any roles.', $userId->toString()));

            return Command::SUCCESS;
        }

        $table = $io->createTable();
        $table->setHeaders(['Role', 'Issuer', 'Assigned', 'Note']);
        foreach ($assignments as $assignment) {
            $table->addRow([
                $assignment->getRole(),
                $assignment->getIssuer(),
                $assignment->getAssigned()->format(DateTimeInterface::ATOM),
                $this->emberNexusConfiguration->hasRole($assignment->getRole()) ? '' : 'role is not defined in the instance configuration and grants nothing',
            ]);
        }
        $table->render();
        $io->newLine();
        $io->finalMessage(sprintf('User <info>%s</info> has %d role assignment(s).', $userId->toString(), count($assignments)));

        return Command::SUCCESS;
    }
}
