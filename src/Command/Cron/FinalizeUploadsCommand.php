<?php

declare(strict_types=1);

namespace App\Command\Cron;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\QueueService;
use App\Service\UploadFinalizationService;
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
 * Creates the files of completed resumable uploads, i.e. merges their chunks. Unlike the other cron commands, which
 * drain what is waiting and exit, this one stays attached to the queue until the time budget is used up, so that a
 * finished upload is picked up immediately instead of at the next scheduled run; the scheduler starts it again
 * every 3 minutes.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'cron:finalize-uploads', description: 'Creates the files of completed resumable uploads by merging their chunks.')]
class FinalizeUploadsCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private UploadFinalizationService $uploadFinalizationService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drain', null, InputOption::VALUE_NONE, 'Terminates as soon as the queue is empty instead of waiting for new uploads until the time budget is used up.');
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
            // a developer running this by hand does not want to wait for a full scheduler window
            $this->io->writeln('  Running interactively; no time limit applied, terminating once the queue is empty.');
        }

        $this->io->writeln('  Finalizing completed uploads...');

        $finalizedUploadCount = $drain || null === $deadline
            ? $this->queueService->consumeQueue(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, $this->finalizeUpload(...), $deadline, $this->failUpload(...))
            : $this->queueService->consumeQueueUntilDeadline(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, $this->finalizeUpload(...), $deadline, $this->failUpload(...));

        $this->io->newLine();
        $this->io->finalMessage(sprintf('Finalized %d upload(s).', $finalizedUploadCount));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $eventData
     */
    private function finalizeUpload(array $eventData): void
    {
        $uploadId = $this->getUploadId($eventData);
        $this->uploadFinalizationService->finalize($uploadId);
        $this->io->writeln(sprintf('  Finalized upload <info>%s</info>.', $uploadId->toString()));
    }

    /**
     * Called once a message was dropped after its last failed try.
     *
     * @param array<string, mixed> $eventData
     */
    private function failUpload(array $eventData): void
    {
        $this->uploadFinalizationService->markUploadAsFailedAfterGivingUp($this->getUploadId($eventData));
    }

    /**
     * @psalm-suppress MixedAssignment
     *
     * @param array<string, mixed> $eventData
     */
    private function getUploadId(array $eventData): Uuid
    {
        $rawUploadId = $eventData['uploadId'] ?? null;
        if (!is_string($rawUploadId) || '' === $rawUploadId) {
            throw new InvalidArgumentException(sprintf("Expected queue message to contain a string 'uploadId', got %s.", get_debug_type($rawUploadId)));
        }

        return Uuid::fromString($rawUploadId);
    }
}
