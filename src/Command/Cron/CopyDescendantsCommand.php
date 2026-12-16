<?php

declare(strict_types=1);

namespace App\Command\Cron;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\QueueService;
use App\Service\WebDav\WebDavCopyService;
use App\Style\EmberNexusStyle;
use App\Type\RabbitMQQueueType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Finishes WebDAV copies which were too large for their request, see {@see WebDavCopyService}. Waits for
 * queued copies until its time budget is used up, and the scheduler starts it again.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'cron:copy-descendants', description: 'Finishes WebDAV copies which were too large for their request.')]
class CopyDescendantsCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private WebDavCopyService $webDavCopyService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drain', null, InputOption::VALUE_NONE, 'Terminates as soon as the queue is empty instead of waiting for new copies until the time budget is used up.');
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
            ? $this->queueService->consumeQueue(RabbitMQQueueType::WEBDAV_COPY_QUEUE, $this->copyDescendants(...), $deadline)
            : $this->queueService->consumeQueueUntilDeadline(RabbitMQQueueType::WEBDAV_COPY_QUEUE, $this->copyDescendants(...), $deadline);

        $this->io->finalMessage(sprintf('Handled %d queued copies.', $count));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $eventData
     */
    private function copyDescendants(array $eventData): void
    {
        $count = $this->webDavCopyService->copyQueued($eventData);
        $this->io->writeln(sprintf('  Copied %d element(s).', $count));
    }
}
