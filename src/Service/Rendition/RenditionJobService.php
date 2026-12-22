<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Service\Worker\WorkerRunService;
use App\Service\Worker\WorkerService;
use EmberNexusBundle\Service\WorkersConfiguration;

/**
 * Asks the rendition workers to generate renditions of an element: workers which are active, have `renditions: true`
 * and match the types and the rule of the element. Uses the code path of `worker:run --element`, so a job which waits
 * already is not created again.
 */
class RenditionJobService
{
    public function __construct(
        private WorkerService $workerService,
        private WorkerRunService $workerRunService,
    ) {
    }

    /**
     * @return array{matched: int, created: int} the number of rendition workers which match the element and the number
     *                                           of jobs which were created, the others were merged with waiting ones
     */
    public function enqueueForElement(NodeElementInterface|RelationElementInterface $element, string $priority = WorkersConfiguration::PRIORITY_NORMAL): array
    {
        $matched = 0;
        $created = 0;
        foreach ($this->workerService->getAll() as $worker) {
            if (!$worker->renditions || !$worker->isActive()) {
                continue;
            }
            $result = $this->workerRunService->enqueueElementIfMatching($worker, $element, $priority);
            if (null === $result) {
                continue;
            }
            ++$matched;
            if ($result) {
                ++$created;
            }
        }

        return ['matched' => $matched, 'created' => $created];
    }
}
