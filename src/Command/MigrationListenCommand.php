<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\QueueService;
use App\Service\Schema\MigrationService;
use App\Style\EmberNexusStyle;
use App\Type\RabbitMQQueueType;
use App\Type\Uuid;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs migrations as soon as they are queued: `PATCH /migration/<uuid>` announces every queued migration in RabbitMQ,
 * this command waits for these messages until its time budget is used up, and the scheduler starts it again. Nothing is
 * polled, the databases are only asked when a message arrives. The message is only a trigger, the migration is checked
 * again before it runs, see {@see MigrationService::runAnnounced()}.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'migration:listen', description: 'Runs migrations as soon as they are queued.')]
class MigrationListenCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private MigrationService $migrationService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drain', null, InputOption::VALUE_NONE, 'Terminates as soon as the queue is empty instead of waiting for new migrations until the time budget is used up.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);
        $this->io->title('Migration listen');

        if ($this->cronExecutionGateService->shouldSkipExecution()) {
            $this->io->finalMessage('Cron is disabled or a backup load or database reset is running; this command terminates early.');

            return Command::SUCCESS;
        }

        $deadline = $this->cronTimeBudgetService->getDeadline();
        $drain = (bool) $input->getOption('drain');
        if (null === $deadline) {
            $this->io->writeln('  Running interactively; no time limit applied, terminating once the queue is empty.');
        }

        $count = $drain || null === $deadline
            ? $this->queueService->consumeQueue(RabbitMQQueueType::MIGRATION_QUEUE, $this->runMigration(...), $deadline)
            : $this->queueService->consumeQueueUntilDeadline(RabbitMQQueueType::MIGRATION_QUEUE, $this->runMigration(...), $deadline);

        $this->io->finalMessage(sprintf('Handled %d announced migration(s).', $count));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $eventData
     */
    private function runMigration(array $eventData): void
    {
        $id = $this->getMigrationId($eventData);
        $status = $this->migrationService->runAnnounced($id);
        $this->io->writeln(sprintf('  %s: %s', $id->toString(), null === $status ? 'skipped' : $status->value));
    }

    /**
     * @param array<string, mixed> $eventData
     */
    private function getMigrationId(array $eventData): Uuid
    {
        $rawId = $eventData['migrationId'] ?? null;
        if (!is_string($rawId) || '' === $rawId) {
            throw new InvalidArgumentException(sprintf("Expected queue message to contain a string 'migrationId', got %s.", get_debug_type($rawId)));
        }

        return Uuid::fromString($rawId);
    }
}
