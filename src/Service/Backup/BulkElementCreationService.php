<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPreCreateEvent;
use App\EventSystem\EntityManager\Event\ElementsCreatedEvent;
use App\Service\ElementFragmentizeService;
use App\Service\ElementTypeService;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use App\Service\ExternalId\ExternalIdStore;
use App\Service\GraphStructureService;
use App\Service\Mphf\ElementTypeOverlayService;
use App\Service\PendingSearchDocumentService;
use App\Type\ElementKind;
use App\Type\ResolvedType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * Creates many elements at once, with the same events as {@see \App\Service\ElementManager::flush()} dispatches for
 * created elements. Used to load backups.
 */
class BulkElementCreationService
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private ElementFragmentizeService $elementFragmentizeService,
        private ElementTypeService $elementTypeService,
        private ElementTypeOverlayService $elementTypeOverlayService,
        private GraphStructureService $graphStructureService,
        private PendingSearchDocumentService $pendingSearchDocumentService,
        private BulkElementWriterService $bulkElementWriterService,
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private ExternalIdStore $externalIdStore,
    ) {
    }

    /**
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function create(array $elements): void
    {
        if ([] === $elements) {
            return;
        }
        foreach ($elements as $element) {
            $this->eventDispatcher->dispatch(new ElementPreCreateEvent($element));
        }
        $createdTypes = $this->registerElementTypes($elements);

        // looks up the types of all start and end nodes at once, fragmentizing needs their labels
        $endpointIds = [];
        foreach ($elements as $element) {
            if (!($element instanceof RelationElementInterface)) {
                continue;
            }
            foreach ([$element->getStart(), $element->getEnd()] as $id) {
                if (null !== $id) {
                    $endpointIds[$id->toString()] = $id;
                }
            }
        }
        $this->elementTypeService->resolveMany(array_values($endpointIds));

        $fragmentGroups = [];
        foreach ($elements as $element) {
            $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
            $fragmentGroups[] = $fragmentGroup;
            // written after the post create events, which add the search access to the document
            $this->pendingSearchDocumentService->hold($element->getId()?->toString() ?? '', $fragmentGroup->getElasticFragment());
        }
        $this->bulkElementWriterService->createElements($fragmentGroups);
        $this->restoreExternalIds($elements);
        $this->graphStructureService->applyPendingInvalidation();

        foreach ($elements as $element) {
            $this->eventDispatcher->dispatch(new ElementPostCreateEvent($element));
        }
        $this->bulkElementWriterService->createSearchDocuments(array_values($this->pendingSearchDocumentService->releaseAll()));
        // listeners of the post create events may have queued changes of their own
        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();

        foreach ($elements as $element) {
            $id = $element->getId();
            if (null !== $id) {
                $this->elementTypeService->forget($id);
            }
        }
        if ([] !== $createdTypes) {
            $this->eventDispatcher->dispatch(new ElementsCreatedEvent($createdTypes));
        }
    }

    /**
     * The mappings of external ids are not part of backups, they are rebuilt from the elements.
     *
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     */
    private function restoreExternalIds(array $elements): void
    {
        $mappings = [];
        foreach ($elements as $element) {
            $externalId = ExternalIdPropertyHelper::get($element);
            $id = $element->getId();
            if (null !== $externalId && null !== $id) {
                $mappings[] = ['externalId' => $externalId, 'elementId' => $id];
            }
        }
        $this->externalIdStore->restore($mappings);
    }

    /**
     * Adds the new elements to the Redis overlay of the id -> type lookup. This has to happen before the database write.
     *
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     *
     * @return array<string, ElementKind> kind of the types of the elements
     */
    private function registerElementTypes(array $elements): array
    {
        $entries = [];
        $createdTypes = [];
        foreach ($elements as $element) {
            $isNode = $element instanceof NodeElementInterface;
            $type = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
            $id = $element->getId();
            if (null === $id || null === $type) {
                continue;
            }
            $kind = $isNode ? ElementKind::NODE : ElementKind::RELATION;
            $createdTypes[$type] ??= $kind;
            $entries[$id->toString()] = (new ResolvedType($kind, $type))->encode();
            $this->graphStructureService->noteType($isNode, $type);
            $this->elementTypeService->forget($id);
        }
        $this->elementTypeOverlayService->registerMany($entries);

        return $createdTypes;
    }
}
