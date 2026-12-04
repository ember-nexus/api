<?php

declare(strict_types=1);

namespace App\EventSystem\Etag\EventListener;

use App\EventSystem\Etag\Event\SchemaRevisionsCollectionEtagEvent;
use App\Service\EtagCalculatorService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The collections of schema related nodes are small and read rarely, so their ETag is calculated for every request
 * instead of being cached in Redis.
 */
class LiveSchemaRevisionsCollectionEtagEventListener
{
    public function __construct(
        private EtagCalculatorService $etagCalculatorService,
    ) {
    }

    #[AsEventListener]
    public function onSchemaRevisionsCollectionEtagEvent(SchemaRevisionsCollectionEtagEvent $event): void
    {
        $event->setEtag($this->etagCalculatorService->calculateSchemaRevisionsCollectionEtag($event->getSchemaId()));
        $event->stopPropagation();
    }
}
