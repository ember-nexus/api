<?php

declare(strict_types=1);

namespace App\Command;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\ElementManager;
use App\Service\Rendition\RenditionJobService;
use App\Service\Rendition\RenditionMaintenanceService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use EmberNexusBundle\Service\WorkersConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Asks the rendition workers to make the stale renditions again: one job per element, with the priority `low`.
 *
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'rendition:regenerate', description: 'Creates jobs for the rendition workers of elements with stale renditions.')]
class RenditionRegenerateCommand extends Command
{
    use CommandInputTrait;

    public function __construct(
        private RenditionMaintenanceService $renditionMaintenanceService,
        private RenditionJobService $renditionJobService,
        private ElementManager $elementManager,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('stale', null, InputOption::VALUE_NONE, 'Regenerate the stale renditions, required.')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Only regenerate the rendition with this name.');
    }

    protected function createInvalidInputException(string $detail): Throwable
    {
        return $this->server500LogicErrorExceptionFactory->createFromTemplate($detail);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new EmberNexusStyle($input, $output);
        $io->title('Rendition regenerate');
        if (!$this->isOptionActive($input, 'stale')) {
            $io->error('Use --stale.');

            return Command::INVALID;
        }

        $elementIds = [];
        $names = [];
        foreach ($this->renditionMaintenanceService->findStale($this->getNullableStringOption($input, 'name')) as $rendition) {
            $elementId = $rendition['elementId'];
            $elementIds[$elementId->toString()] = $elementId;
            $names[$elementId->toString()][] = $rendition['name'];
        }
        $created = 0;
        $withoutWorker = 0;
        foreach ($elementIds as $elementId) {
            $element = $this->elementManager->getElement($elementId);
            if (null === $element) {
                continue;
            }
            $result = $this->renditionJobService->enqueueForElement($element, $names[$elementId->toString()], WorkersConfiguration::PRIORITY_LOW);
            $created += $result['created'];
            if (0 === $result['matched']) {
                ++$withoutWorker;
            }
        }
        $io->finalMessage(sprintf('%d element(s) with stale renditions, %d job(s) created, %d element(s) without matching rendition worker.', count($elementIds), $created, $withoutWorker));

        return Command::SUCCESS;
    }
}
