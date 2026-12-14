<?php

declare(strict_types=1);

namespace App\Command\Cron;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\DescendantDeletionService;
use App\Service\QueueService;
use App\Style\EmberNexusStyle;
use App\Type\RabbitMQQueueType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes elements which lost their owner through a deletion, see {@see DescendantDeletionService}. Waits for
 * queued deletions until its time budget is used up, and the scheduler starts it again.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'cron:delete-descendants', description: 'Deletes elements which lost their owner through a deletion.')]
class DeleteDescendantsCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private DescendantDeletionService $descendantDeletionService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drain', null, InputOption::VALUE_NONE, 'Terminates as soon as the queue is empty instead of waiting for new deletions until the time budget is used up.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);
        $this->io->title('Cron');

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
            ? $this->queueService->consumeQueue(RabbitMQQueueType::RECURSIVE_DELETION_QUEUE, $this->deleteDescendants(...), $deadline)
            : $this->queueService->consumeQueueUntilDeadline(RabbitMQQueueType::RECURSIVE_DELETION_QUEUE, $this->deleteDescendants(...), $deadline);

        $this->io->finalMessage(sprintf('Handled %d queued deletion(s).', $count));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $eventData
     */
    private function deleteDescendants(array $eventData): void
    {
        $count = $this->descendantDeletionService->deleteDescendants($eventData);
        $this->io->writeln(sprintf('  Deleted or emptied %d element(s).', $count));
    }
}
