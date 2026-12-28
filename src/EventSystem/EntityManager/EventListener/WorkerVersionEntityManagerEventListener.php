<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPostDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\Service\Worker\WorkerService;
use App\Service\Worker\WorkerVersionService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Increments the version of the workers whenever a worker or a `RUNS_AS` relation is written, also when that happens
 * indirectly, e.g. because the user of a worker is deleted and its relations are deleted with it.
 */
class WorkerVersionEntityManagerEventListener
{
    public function __construct(
        private WorkerVersionService $workerVersionService,
    ) {
    }

    #[AsEventListener]
    public function onElementPostCreate(ElementPostCreateEvent $event): void
    {
        $this->handle($event->getElement());
    }

    #[AsEventListener]
    public function onElementPostMerge(ElementPostMergeEvent $event): void
    {
        $this->handle($event->getElement());
    }

    #[AsEventListener]
    public function onElementPostDelete(ElementPostDeleteEvent $event): void
    {
        $this->handle($event->getElement());
    }

    private function handle(NodeElementInterface|RelationElementInterface $element): void
    {
        $isWorker = $element instanceof NodeElementInterface ? WorkerService::LABEL === $element->getLabel() : WorkerService::RUNS_AS === $element->getType();
        if ($isWorker) {
            $this->workerVersionService->increment();
        }
    }
}
