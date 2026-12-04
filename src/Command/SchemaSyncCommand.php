<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CronExecutionGateService;
use App\Service\Schema\SchemaService;
use App\Style\EmberNexusStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'schema:sync', description: 'Creates the schemas of all built-in types and of all types without schema, and repairs the stored built-in schemas.')]
class SchemaSyncCommand extends Command
{
    public function __construct(
        private SchemaService $schemaService,
        private CronExecutionGateService $cronExecutionGateService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Schema sync');
        if ($this->cronExecutionGateService->shouldSkipExecution()) {
            $io->finalMessage('Cron is disabled or a backup load or database reset is running; this command terminates early.');

            return Command::SUCCESS;
        }

        $result = $this->schemaService->sync(static fn (string $name) => $io->writeln(sprintf('    + %s', $name)));
        $io->writeln(sprintf(
            '  <info>%d</info> schemas created, <info>%d</info> built-in schemas repaired, <info>%d</info> were up to date.',
            $result['created'],
            $result['updated'],
            $result['unchanged'],
        ));
        $io->finalMessage('Done.');

        return Command::SUCCESS;
    }
}
