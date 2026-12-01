<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CronExecutionGateService;
use App\Service\MaintenanceLockService;
use App\Service\Schema\MigrationService;
use App\Style\EmberNexusStyle;
use App\Type\MaintenanceLockType;
use App\Type\Schema\MigrationStatus;
use App\Type\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 * @psalm-suppress MixedAssignment
 */
#[AsCommand(name: 'migration:run', description: 'Runs all queued migrations, or the given one regardless of whether it was queued.')]
class MigrationRunCommand extends Command
{
    public function __construct(
        private MigrationService $migrationService,
        private CronExecutionGateService $cronExecutionGateService,
        private MaintenanceLockService $maintenanceLockService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'Id of a migration which is run now, even if it was not queued.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Migration run');
        $id = $input->getArgument('id');
        if (is_string($id)) {
            // an explicitly named migration runs even if cron is disabled, but never while the databases are reset or a
            // backup is loaded
            if ($this->maintenanceLockService->isHeld(MaintenanceLockType::DATABASE)) {
                $io->finalMessage('A backup load or database reset is running; the migration is not run.');

                return Command::FAILURE;
            }
            $status = $this->migrationService->run(Uuid::fromString($id), true);
            $io->finalMessage(sprintf('Migration finished with status %s.', $status->value));

            return MigrationStatus::SUCCEEDED === $status ? Command::SUCCESS : Command::FAILURE;
        }
        if ($this->cronExecutionGateService->shouldSkipExecution()) {
            $io->finalMessage('Cron is disabled or a backup load or database reset is running; this command terminates early.');

            return Command::SUCCESS;
        }

        $result = $this->migrationService->runQueued(
            static fn (Uuid $migrationId, MigrationStatus $status) => $io->writeln(sprintf('  %s: %s', $migrationId->toString(), $status->value))
        );
        $io->writeln(sprintf('  <info>%d</info> succeeded, <info>%d</info> failed, <info>%d</info> interrupted.', $result['succeeded'], $result['failed'], $result['interrupted']));
        $io->finalMessage('Done.');

        return Command::SUCCESS;
    }
}
