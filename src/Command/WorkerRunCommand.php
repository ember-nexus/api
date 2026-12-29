<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Worker\WorkerRunService;
use App\Service\Worker\WorkerService;
use App\Style\EmberNexusStyle;
use App\Type\Uuid;
use EmberNexusBundle\Service\WorkersConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Creates jobs for a worker without a lifecycle event: for one element, or for all elements which match the types and
 * the rule of the worker (e.g. after the worker was added to an instance with existing data).
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'worker:run', description: 'Creates jobs for a worker for one element or for all matching elements.')]
class WorkerRunCommand extends Command
{
    private EmberNexusStyle $io;

    public function __construct(
        private WorkerService $workerService,
        private WorkerRunService $workerRunService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('worker', InputArgument::REQUIRED, 'The id or the name of the worker.')
            ->addOption('element', null, InputOption::VALUE_REQUIRED, 'The id of the element to create one job for, with the priority normal by default.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Creates jobs for all elements which match the types and the rule of the worker, with the priority low by default.')
            ->addOption('priority', null, InputOption::VALUE_REQUIRED, 'The priority of the jobs: high, normal or low.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);
        $this->io->title('Worker run');

        /** @psalm-suppress MixedAssignment */
        /** @psalm-suppress MixedAssignment */
        $element = $input->getOption('element');
        $all = $input->getOption('all');
        if ($all === (null !== $element)) {
            $this->io->error('Use exactly one of --element and --all.');

            return Command::INVALID;
        }
        /** @psalm-suppress MixedAssignment */
        /** @psalm-suppress MixedAssignment */
        $priority = $input->getOption('priority');
        $priority ??= $all ? WorkersConfiguration::PRIORITY_LOW : WorkersConfiguration::PRIORITY_NORMAL;
        /** @psalm-suppress TypeDoesNotContainType the input is not guaranteed at runtime */
        if (!is_string($priority) || !in_array($priority, WorkersConfiguration::PRIORITIES, true)) {
            $this->io->error('The priority has to be high, normal or low.');

            return Command::INVALID;
        }
        /** @psalm-suppress MixedAssignment */
        /** @psalm-suppress MixedAssignment */
        $workerName = $input->getArgument('worker');
        /** @psalm-suppress TypeDoesNotContainType, RedundantCondition the input is not guaranteed at runtime */
        $worker = is_string($workerName) ? $this->workerService->find($workerName) : null;
        if (null === $worker) {
            $this->io->error('The worker does not exist.');

            return Command::FAILURE;
        }
        if (!$worker->isActive()) {
            $this->io->warning('The worker is disabled or has no user, it does not receive the jobs before it is enabled.');
        }

        try {
            if ($all) {
                $result = $this->workerRunService->enqueueAll(
                    $worker,
                    $priority,
                    fn (int $created, int $merged) => $this->io->writeln(sprintf('  %d job(s) created, %d merged.', $created, $merged)),
                    fn () => $this->io->writeln('  The queue is full, waiting.'),
                );
                $this->io->finalMessage(sprintf('Created %d job(s), merged %d, %d element(s) did not satisfy the rule.', $result['created'], $result['merged'], $result['skipped']));

                return Command::SUCCESS;
            }
            $created = $this->workerRunService->enqueueElement($worker, Uuid::fromString(is_string($element) ? $element : ''), $priority);
            $this->io->finalMessage($created ? 'Created one job.' : 'The job was merged with a waiting job.');

            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $this->io->error($throwable->getMessage());

            return Command::FAILURE;
        }
    }
}
