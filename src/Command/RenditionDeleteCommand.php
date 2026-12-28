<?php

declare(strict_types=1);

namespace App\Command;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\Rendition\RenditionMaintenanceService;
use App\Service\Rendition\RenditionService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Deletes stale renditions (metadata and object), or the leftovers: S3 objects without metadata and metadata without S3
 * object.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'rendition:delete', description: 'Deletes stale renditions or orphaned S3 objects and metadata.')]
class RenditionDeleteCommand extends Command
{
    use CommandInputTrait;

    public function __construct(
        private RenditionMaintenanceService $renditionMaintenanceService,
        private RenditionService $renditionService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('stale', null, InputOption::VALUE_NONE, 'Delete the renditions which were made from another file than the current one.')
            ->addOption('orphaned', null, InputOption::VALUE_NONE, 'Delete S3 objects without metadata and metadata without S3 object.')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Only delete the rendition with this name.');
    }

    protected function createInvalidInputException(string $detail): Throwable
    {
        return $this->server500LogicErrorExceptionFactory->createFromTemplate($detail);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Rendition delete');
        $stale = $this->isOptionActive($input, 'stale');
        $orphaned = $this->isOptionActive($input, 'orphaned');
        if ($stale === $orphaned) {
            $io->error('Use exactly one of --stale and --orphaned.');

            return Command::INVALID;
        }
        $name = $this->getNullableStringOption($input, 'name');

        $deleted = 0;
        if ($stale) {
            foreach (iterator_to_array($this->renditionMaintenanceService->findStale($name), false) as $rendition) {
                $deleted += count($this->renditionService->deleteRenditions(
                    $rendition['elementId'],
                    fn (string $renditionName, array $metadata, ?string $sourceHash): bool => $renditionName === $rendition['name'] && $this->renditionService->isStale($metadata, $sourceHash)
                ));
            }
        } else {
            foreach (iterator_to_array($this->renditionMaintenanceService->findMetadataWithoutObject($name), false) as $rendition) {
                $deleted += count($this->renditionService->removeMetadata($rendition['elementId'], static fn (string $renditionName, array $current): bool => $renditionName === $rendition['name'] && RenditionService::isSameObject($current, $rendition['metadata'])));
            }
            foreach (iterator_to_array($this->renditionMaintenanceService->findOrphanedObjects($name), false) as $object) {
                $this->renditionMaintenanceService->deleteObject($object['key']);
                ++$deleted;
            }
        }
        $io->finalMessage(sprintf('Deleted %d item(s).', $deleted));

        return Command::SUCCESS;
    }
}
