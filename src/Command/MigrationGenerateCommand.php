<?php

declare(strict_types=1);

namespace App\Command;

use App\Helper\MixedHelper;
use App\Service\Schema\MigrationService;
use App\Service\Schema\SchemaService;
use App\Style\EmberNexusStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 * @psalm-suppress MixedAssignment
 */
#[AsCommand(name: 'migration:generate', description: 'Generates migrations which apply the schemas to the database; they are run with migration:run.')]
class MigrationGenerateCommand extends Command
{
    public function __construct(
        private MigrationService $migrationService,
        private SchemaService $schemaService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('type', InputArgument::OPTIONAL, 'Name of the type whose schema is migrated, all schemas if omitted.')
            ->addOption('queue', null, InputOption::VALUE_NONE, 'Queues the generated migrations, so that the next migration:run executes them.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only prints the steps which the migrations would have.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Migration generate');
        $type = $input->getArgument('type');
        $names = is_string($type) ? [$type] : $this->schemaService->listNames();
        $dryRun = (bool) $input->getOption('dry-run');

        $generated = 0;
        foreach ($names as $name) {
            $steps = $this->migrationService->plan($name);
            if ([] === $steps) {
                continue;
            }
            $io->writeln(sprintf('  <info>%s</info>', $name));
            foreach ($steps as $step) {
                $io->writeln(sprintf('    - %s', MixedHelper::toString($step['description'])));
            }
            if ($dryRun) {
                continue;
            }
            $id = $this->migrationService->generate($name, $steps);
            if (null === $id) {
                continue;
            }
            ++$generated;
            if ($input->getOption('queue')) {
                $this->migrationService->queue($id);
            }
            $io->writeln(sprintf('    migration <info>%s</info>', $id->toString()));
        }
        $io->finalMessage($dryRun ? 'Dry run, nothing was generated.' : sprintf('Generated %d migrations.', $generated));

        return Command::SUCCESS;
    }
}
