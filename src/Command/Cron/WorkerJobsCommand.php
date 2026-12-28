<?php

declare(strict_types=1);

namespace App\Command\Cron;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\QueueService;
use App\Service\Worker\WorkerCleanupService;
use App\Service\Worker\WorkerJobService;
use App\Service\Worker\WorkerMatchingService;
use App\Service\Worker\WorkerQueueService;
use App\Service\Worker\WorkerService;
use App\Style\EmberNexusStyle;
use App\Type\RabbitMQQueueType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The background work of workers: matches events which were deferred or could not be matched in their request, checks
 * the reminders of jobs (deadlines and retries) and replays dead letters. Listens until its time budget is used up, so
 * most jobs are created within seconds; the scheduler starts it again.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'cron:worker-jobs', description: 'Matches deferred events with workers, checks the deadlines of jobs and replays dead letters.')]
class WorkerJobsCommand extends Command
{
    private const int SLEEP_IN_SECONDS = 1;
    private const int DEAD_LETTER_INTERVAL_IN_SECONDS = 60;

    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private WorkerQueueService $workerQueueService,
        private WorkerMatchingService $workerMatchingService,
        private WorkerJobService $workerJobService,
        private WorkerService $workerService,
        private WorkerCleanupService $workerCleanupService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drain', null, InputOption::VALUE_NONE, 'Terminates as soon as nothing is left to do instead of waiting for new work until the time budget is used up.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);
        $this->io->title('Worker jobs');

        if ($this->cronExecutionGateService->shouldSkipExecution()) {
            $this->io->finalMessage('Cron is disabled or a backup load or database reset is running; this command terminates early.');

            return Command::SUCCESS;
        }

        $deadline = $this->cronTimeBudgetService->getDeadline();
        $drain = (bool) $input->getOption('drain') || null === $deadline;
        $lastDeadLetterRun = 0;
        $total = 0;
        do {
            $handled = $this->queueService->consumeQueue(RabbitMQQueueType::WORKER_MATCHING_QUEUE, $this->matchEvent(...), $deadline);
            $handled += $this->checkReminders($deadline);
            if (time() - $lastDeadLetterRun >= self::DEAD_LETTER_INTERVAL_IN_SECONDS || $drain) {
                $lastDeadLetterRun = time();
                $handled += $this->replayDeadLetters();
                $this->cleanDeletedWorkers();
            }
            $total += $handled;
            if (0 === $handled) {
                if ($drain) {
                    break;
                }
                sleep(self::SLEEP_IN_SECONDS);
            }
        } while (null === $deadline || time() < $deadline);

        $this->io->finalMessage(sprintf('Handled %d event(s), reminder(s) and dead letter(s).', $total));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function matchEvent(array $message): void
    {
        $jobs = $this->workerMatchingService->matchMessage($message);
        $this->io->writeln(sprintf('  Matched an event, %d job(s) created.', count($jobs)));
    }

    private function checkReminders(?int $deadline): int
    {
        $handled = 0;
        while (null === $deadline || time() < $deadline) {
            $message = $this->workerQueueService->get(WorkerQueueService::JOB_TIMEOUT_EXPIRED_QUEUE);
            if (null === $message) {
                break;
            }
            try {
                $this->workerJobService->handleReminder($message->data);
            } catch (Throwable $throwable) {
                // e.g. Redis or RabbitMQ is not reachable; the reminder is checked again in the next run
                $message->requeue();
                $this->io->warning('A reminder could not be handled: '.$throwable->getMessage());

                break;
            }
            $message->ack();
            ++$handled;
        }

        return $handled;
    }

    private function cleanDeletedWorkers(): void
    {
        foreach ($this->workerCleanupService->getDeletedWorkerIds() as $workerId) {
            $this->workerCleanupService->cleanDeletedWorker($workerId);
        }
    }

    private function replayDeadLetters(): int
    {
        $replayed = 0;
        foreach ($this->workerService->getAll() as $worker) {
            $replayed += $this->workerJobService->replayDeadLetters($worker->id->toString());
        }

        return $replayed;
    }
}
