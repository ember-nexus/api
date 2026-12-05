<?php

declare(strict_types=1);

namespace App\Command\Cron;

use App\Service\CronExecutionGateService;
use App\Service\CronTimeBudgetService;
use App\Service\Embedding\EmbeddingCalculationService;
use App\Service\QueueService;
use App\Style\EmberNexusStyle;
use App\Type\RabbitMQQueueType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'cron:calculate-embeddings', description: 'Calculates the vectors of embeddings, for elements whose texts changed.')]
class CalculateEmbeddingsCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private CronExecutionGateService $cronExecutionGateService,
        private CronTimeBudgetService $cronTimeBudgetService,
        private QueueService $queueService,
        private EmbeddingCalculationService $embeddingCalculationService,
    ) {
        parent::__construct();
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
        if (null === $deadline) {
            $this->io->writeln('  Running interactively; no time limit applied.');
        }

        $this->io->writeln('  Calculating embeddings of changed elements...');

        $processedElementCount = $this->queueService->consumeQueueInBatches(
            RabbitMQQueueType::EMBEDDING_QUEUE,
            $this->embeddingCalculationService->getQueueBatchSize(),
            fn (array $batch): array => $this->embeddingCalculationService->calculate($batch, $deadline),
            $deadline
        );

        $this->io->newLine();
        $this->io->finalMessage(sprintf('Processed %d queued element(s).', $processedElementCount));

        return Command::SUCCESS;
    }
}
