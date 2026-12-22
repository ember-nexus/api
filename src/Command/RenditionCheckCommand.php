<?php

declare(strict_types=1);

namespace App\Command;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\Rendition\RenditionMaintenanceService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Reports stale renditions, metadata without an object and objects without metadata. Without options everything is
 * checked. Exits with a failure if something was found.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'rendition:check', description: 'Reports stale renditions, metadata without S3 object and S3 objects without metadata.')]
class RenditionCheckCommand extends Command
{
    use CommandInputTrait;

    public function __construct(
        private RenditionMaintenanceService $renditionMaintenanceService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('stale', null, InputOption::VALUE_NONE, 'Report renditions which were made from another file than the current one.')
            ->addOption('orphaned', null, InputOption::VALUE_NONE, 'Report S3 objects without metadata and metadata without S3 object.')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Only check the rendition with this name.');
    }

    protected function createInvalidInputException(string $detail): Throwable
    {
        return $this->server500LogicErrorExceptionFactory->createFromTemplate($detail);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Rendition check');
        $stale = $this->isOptionActive($input, 'stale');
        $orphaned = $this->isOptionActive($input, 'orphaned');
        if (!$stale && !$orphaned) {
            $stale = $orphaned = true;
        }
        $name = $this->getNullableStringOption($input, 'name');

        $problems = 0;
        if ($stale) {
            foreach ($this->renditionMaintenanceService->findStale($name) as $rendition) {
                $io->writeln(sprintf('Stale: rendition <info>%s</info> of element <info>%s</info>', $rendition['name'], $rendition['elementId']->toString()));
                ++$problems;
            }
        }
        if ($orphaned) {
            foreach ($this->renditionMaintenanceService->findMetadataWithoutObject($name) as $rendition) {
                $io->writeln(sprintf('Missing object: rendition <info>%s</info> of element <info>%s</info> has no S3 object', $rendition['name'], $rendition['elementId']->toString()));
                ++$problems;
            }
            foreach ($this->renditionMaintenanceService->findOrphanedObjects($name) as $object) {
                $io->writeln(sprintf('Orphaned object: <info>%s</info> has no metadata', $object['key']));
                ++$problems;
            }
        }
        if (0 === $problems) {
            $io->finalMessage('No problems found.');

            return Command::SUCCESS;
        }
        $io->error(sprintf('Found %d problem(s).', $problems));

        return Command::FAILURE;
    }
}
