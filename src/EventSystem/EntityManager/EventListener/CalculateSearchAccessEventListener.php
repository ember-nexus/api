<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\Service\AppStateService;
use App\Service\PendingSearchDocumentService;
use App\Service\SearchAccessCalculatorService;
use App\Type\AppStateType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Syndesi\ElasticDataStructures\Type\Document;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;

class CalculateSearchAccessEventListener
{
    public function __construct(
        private AppStateService $appStateService,
        private ElasticEntityManager $elasticEntityManager,
        private SearchAccessCalculatorService $searchAccessCalculatorService,
        private PendingSearchDocumentService $pendingSearchDocumentService,
    ) {
    }

    #[AsEventListener]
    public function onElementPostCreate(ElementPostCreateEvent $event): void
    {
        if ($event->isBatched()) {
            return;
        }
        if (AppStateType::LOADING_BACKUP === $this->appStateService->getAppState()) {
            // calculating search access on partial data does not make sense, backup:load does it once all is loaded
            return;
        }
        $this->handleEvent($event);
    }

    public function handleEvent(ElementPostCreateEvent $event): void
    {
        $element = $event->getElement();
        $elementId = $element->getId();
        if (!$elementId) {
            return;
        }

        $access = $this->searchAccessCalculatorService->calculateSearchAccess($element);

        $pendingDocument = $this->pendingSearchDocumentService->get($elementId->toString());
        if (null !== $pendingDocument) {
            // the element is created right now, its document is written once this property is added
            $pendingDocument->addProperties([
                '_groupsWithSearchAccess' => $access['groups'],
                '_usersWithSearchAccess' => $access['users'],
            ]);

            return;
        }

        $document = new Document();
        $document
            ->setIdentifier($elementId->toString())
            ->setIndex($this->searchAccessCalculatorService->getIndexForElement($element))
            ->addProperties([
                '_groupsWithSearchAccess' => $access['groups'],
                '_usersWithSearchAccess' => $access['users'],
            ]);

        $this->elasticEntityManager->merge($document);
    }
}
