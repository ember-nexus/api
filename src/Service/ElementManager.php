<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPostDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\EventSystem\EntityManager\Event\ElementPreCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPreDeleteEvent;
use App\EventSystem\EntityManager\Event\ElementPreMergeEvent;
use App\EventSystem\EntityManager\Event\ElementsCreatedEvent;
use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\Neo4jClientHelper;
use App\Helper\ReservedPropertyNameHelper;
use App\Service\Mphf\ElementTypeOverlayService;
use App\Service\Rendition\RenditionMetadataStore;
use App\Service\Rendition\RenditionService;
use App\Type\ElementKind;
use App\Type\FragmentGroup;
use App\Type\ResolvedType;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Types\Node;
use Laudis\Neo4j\Types\Relationship;
use MongoDB\Model\BSONDocument;
use OutOfBoundsException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoDataStructures\Contract\DocumentInterface;
use Syndesi\MongoDataStructures\Type\Document;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class ElementManager
{
    /**
     * @var array<NodeElementInterface|RelationElementInterface>
     */
    private array $createQueue = [];
    /**
     * @var array<NodeElementInterface|RelationElementInterface>
     */
    private array $mergeQueue = [];
    /**
     * @var array<NodeElementInterface|RelationElementInterface>
     */
    private array $deleteQueue = [];

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private MongoEntityManager $mongoEntityManager,
        private ElasticEntityManager $elasticEntityManager,
        private ElementFragmentizeService $elementFragmentizeService,
        private ElementDefragmentizeService $elementDefragmentizeService,
        private Neo4jClientHelper $neo4jClientHelper,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private ElementTypeService $elementTypeService,
        private ElementTypeOverlayService $elementTypeOverlayService,
        private GraphStructureService $graphStructureService,
        private PendingSearchDocumentService $pendingSearchDocumentService,
        private AccessResultCacheService $accessResultCacheService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    public function create(NodeElementInterface|RelationElementInterface $element): static
    {
        $this->createQueue[] = $element;

        return $this;
    }

    public function merge(NodeElementInterface|RelationElementInterface $element): static
    {
        $this->mergeQueue[] = $element;

        return $this;
    }

    public function delete(NodeElementInterface|RelationElementInterface $element): static
    {
        $this->deleteQueue[] = $element;

        return $this;
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function flush(): static
    {
        $this->accessResultCacheService->forget();
        foreach ($this->createQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPreCreateEvent($element));
            $this->registerElementType($element);
            $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
            $this->cypherEntityManager->create($fragmentGroup->getCypherFragment());
            $this->mongoEntityManager->create($fragmentGroup->getMongoFragment());
            // written after the post create events, which add the search access to the document
            $elasticDocument = $fragmentGroup->getElasticFragment();
            $this->pendingSearchDocumentService->hold($element->getId()?->toString() ?? '', $elasticDocument);
        }

        /** @var array<string, true> $filesChanged */
        $filesChanged = [];
        foreach ($this->mergeQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPreMergeEvent($element));
            // merging creates the element if it does not exist yet; the type is registered in any case, as the lookup
            // table answers with a (wrong) candidate for ids it does not know and can't be asked whether it knows one
            $this->registerElementType($element);
            $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
            $storedMongoDocument = $this->getStoredMongoDocument($fragmentGroup);
            if ($this->hasDifferentFile($element, $storedMongoDocument)) {
                $filesChanged[$element->getId()?->toString() ?? ''] = true;
            }
            $this->logIfMongoDocumentMissing($element, $storedMongoDocument, 'updated');
            $this->prepareMergeFragments($element, $fragmentGroup, $storedMongoDocument);
            $this->cypherEntityManager->merge($fragmentGroup->getCypherFragment());
            $this->logIfElasticDocumentMissing($element, $fragmentGroup, 'updated');
            // merging into Mongo/Elasticsearch upserts, so a missing document is created rather than left absent
            $this->mongoEntityManager->merge($fragmentGroup->getMongoFragment());
            $this->elasticEntityManager->merge($fragmentGroup->getElasticFragment());
        }

        foreach ($this->deleteQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPreDeleteEvent($element));
            $fragmentGroup = $this->elementFragmentizeService->fragmentize($element);
            $this->cypherEntityManager->delete($fragmentGroup->getCypherFragment());
            $this->logIfMongoDocumentMissing($element, $this->getStoredMongoDocument($fragmentGroup), 'deleted');
            // deleting a missing Mongo document is a no-op, but the Elasticsearch client throws on a missing one, so
            // it is only called when the document actually exists
            $this->mongoEntityManager->delete($fragmentGroup->getMongoFragment());
            if (!$this->logIfElasticDocumentMissing($element, $fragmentGroup, 'deleted')) {
                $this->elasticEntityManager->delete($fragmentGroup->getElasticFragment());
            }
        }

        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();
        $this->accessResultCacheService->forget();
        // the elements are written, so a new type is part of the structure a reload reads from now on
        $this->graphStructureService->applyPendingInvalidation();

        foreach ($this->createQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPostCreateEvent($element));
        }
        foreach ($this->pendingSearchDocumentService->releaseAll() as $elasticDocument) {
            $this->elasticEntityManager->create($elasticDocument);
        }

        foreach ($this->mergeQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPostMergeEvent($element));
        }

        foreach ($this->deleteQueue as $element) {
            $this->eventDispatcher->dispatch(new ElementPostDeleteEvent($element));
        }

        $this->cypherEntityManager->flush();
        $this->mongoEntityManager->flush();
        $this->elasticEntityManager->flush();
        $this->accessResultCacheService->forget();

        foreach ([...$this->createQueue, ...$this->deleteQueue] as $element) {
            $id = $element->getId();
            if (null !== $id) {
                $this->elementTypeService->forget($id);
            }
        }

        $createdTypes = [];
        foreach ($this->createQueue as $element) {
            $type = $this->getTypeOfElement($element);
            if (null !== $type) {
                $createdTypes[$type] ??= $element instanceof NodeElementInterface ? ElementKind::NODE : ElementKind::RELATION;
            }
        }

        $flushed = new ElementsFlushedEvent(array_values($this->createQueue), array_values($this->mergeQueue), array_values($this->deleteQueue), $filesChanged);
        $this->createQueue = [];
        $this->mergeQueue = [];
        $this->deleteQueue = [];

        if ([] !== $createdTypes) {
            // dispatched with empty queues, listeners may write elements themselves
            $this->eventDispatcher->dispatch(new ElementsCreatedEvent($createdTypes));
        }
        if ([] !== $flushed->getCreated() || [] !== $flushed->getMerged() || [] !== $flushed->getDeleted()) {
            // dispatched with empty queues, like the event above
            $this->eventDispatcher->dispatch($flushed);
        }

        return $this;
    }

    /**
     * Adjusts the fragments of an element which is merged into the stored one; also used by bulk updates.
     */
    public function prepareMergeFragments(NodeElementInterface|RelationElementInterface $element, FragmentGroup $fragmentGroup, ?DocumentInterface $storedMongoDocument): void
    {
        $this->removeRenditions($element, $fragmentGroup);
        $this->clearPropertiesWhichChangedTheirStore($fragmentGroup, $storedMongoDocument);
    }

    /**
     * Drops everything which was queued but not flushed, e.g. after a failed flush, so that the next flush does not
     * run into the same failure again.
     */
    public function clear(): static
    {
        $this->createQueue = [];
        $this->mergeQueue = [];
        $this->deleteQueue = [];
        $this->cypherEntityManager->clear();
        $this->mongoEntityManager->clear();
        $this->elasticEntityManager->clear();
        $this->pendingSearchDocumentService->reset();

        return $this;
    }

    /**
     * Whether the file of the element differs from the stored one (or is new), which makes the write a file change for
     * lifecycle events. Compared by the hash of the file; elements without a stored document have no stored file.
     */
    private function hasDifferentFile(NodeElementInterface|RelationElementInterface $element, ?DocumentInterface $storedMongoDocument): bool
    {
        $file = $element->hasProperty('file') ? $element->getProperty('file') : null;
        /** @psalm-suppress MixedAssignment */
        $stored = $storedMongoDocument?->getProperties()['file'] ?? null;
        if (!is_array($file)) {
            // the file is removed
            return null === $file && $element->hasProperty('file') && null !== $stored;
        }
        if (null === $stored) {
            return true;
        }
        // stored values can be BSON types, which are not arrays but encode to the same JSON
        /** @psalm-suppress MixedAssignment */
        $stored = \Safe\json_decode(\Safe\json_encode($stored), true);
        /** @psalm-suppress MixedAssignment, MixedArrayAccess */
        $storedHash = is_array($stored) && is_array($stored['hash'] ?? null) ? ($stored['hash']['sha256'] ?? null) : null;
        /** @psalm-suppress MixedAssignment, MixedArrayAccess */
        $hash = is_array($file['hash'] ?? null) ? ($file['hash']['sha256'] ?? null) : null;

        return null === $hash || $hash !== $storedHash;
    }

    private function getTypeOfElement(NodeElementInterface|RelationElementInterface $element): ?string
    {
        return $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
    }

    /**
     * Remembers the type of a new element in the Redis overlay of the id -> type lookup. This has to happen before the
     * database write: from then on the element is resolvable even though it is not part of the loaded lookup table.
     */
    private function registerElementType(NodeElementInterface|RelationElementInterface $element): void
    {
        $id = $element->getId();
        $type = $this->getTypeOfElement($element);
        if (null === $id || null === $type) {
            return;
        }
        $kind = $element instanceof NodeElementInterface ? ElementKind::NODE : ElementKind::RELATION;
        $this->elementTypeOverlayService->register($id->toString(), (new ResolvedType($kind, $type))->encode());
        $this->graphStructureService->noteType(ElementKind::NODE === $kind, $type);
        $this->elementTypeService->forget($id);
    }

    private function requireString(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected %s to be string, not %s.', $name, get_debug_type($value))); // @codeCoverageIgnore
        }

        return $value;
    }

    private function getStoredMongoDocument(FragmentGroup $fragmentGroup): ?DocumentInterface
    {
        $mongoFragment = $fragmentGroup->getMongoFragment();
        $collection = $this->requireString($mongoFragment->getCollection(), 'mongo collection');
        $identifier = $this->requireString($mongoFragment->getIdentifier(), 'mongo document identifier');

        return $this->mongoEntityManager->getOneByIdentifier($collection, $identifier);
    }

    /**
     * Returns true if the element's Mongo document did not exist (and logged a notice for it).
     */
    private function logIfMongoDocumentMissing(NodeElementInterface|RelationElementInterface $element, ?DocumentInterface $storedMongoDocument, string $verb): bool
    {
        if (null !== $storedMongoDocument) {
            return false;
        }
        $this->logger->notice(sprintf(
            "To be %s element with id '%s' does not have a MongoDB document.",
            $verb,
            $element->getId()?->toString() ?? 'null'
        ));

        return true;
    }

    /**
     * Only {@see RenditionMetadataStore} writes renditions: the element was read before, and writing them back would
     * revert what was written since. A value of null still removes them.
     */
    private function removeRenditions(NodeElementInterface|RelationElementInterface $element, FragmentGroup $fragmentGroup): void
    {
        if (!$element->hasProperty(RenditionService::PROPERTY) || null === $element->getProperty(RenditionService::PROPERTY)) {
            return;
        }
        $fragmentGroup->getCypherFragment()->removeProperty(RenditionService::PROPERTY);
        $fragmentGroup->getMongoFragment()->removeProperty(RenditionService::PROPERTY);
        $fragmentGroup->getElasticFragment()->removeProperty(RenditionService::PROPERTY);
    }

    /**
     * A property is stored in exactly one place: short scalars in Neo4j, long strings, arrays and objects in MongoDB
     * (with a placeholder in Neo4j). Neo4j merges with `SET += properties` and MongoDB with `$set`, neither removes a
     * key which is missing in the update, so a property which moves from one store to the other is explicitly set to
     * null in the store it left: a stale short value in Neo4j would otherwise shadow the new long value when reading,
     * and a stale long value would stay in MongoDB.
     *
     * Neo4j drops a property set to null. The key is only written as null to MongoDB if the stored document actually
     * holds it, so documents do not fill up with nulls for the many properties which never lived there.
     */
    private function clearPropertiesWhichChangedTheirStore(FragmentGroup $fragmentGroup, ?DocumentInterface $storedMongoDocument): void
    {
        $cypherFragment = $fragmentGroup->getCypherFragment();
        $mongoFragment = $fragmentGroup->getMongoFragment();

        foreach (array_keys(ReservedPropertyNameHelper::removeReservedPropertyNamesFromArray($mongoFragment->getProperties())) as $name) {
            if (!array_key_exists($name, $cypherFragment->getProperties())) {
                $cypherFragment->addProperty($name, null);
            }
        }

        if (null === $storedMongoDocument) {
            return;
        }
        // only keys which now live in Neo4j are cleared, other keys of the document are not this method's business
        $storedNames = array_keys(ReservedPropertyNameHelper::removeReservedPropertyNamesFromArray($storedMongoDocument->getProperties()));
        foreach (array_keys(ReservedPropertyNameHelper::removeReservedPropertyNamesFromArray($cypherFragment->getProperties())) as $name) {
            if (in_array($name, $storedNames, true) && !array_key_exists($name, $mongoFragment->getProperties())) {
                $mongoFragment->addProperty($name, null);
            }
        }
    }

    /**
     * Returns true if the element's Elasticsearch document did not exist (and logged a notice for it). On delete,
     * callers must skip the actual delete call themselves when this returns true.
     */
    private function logIfElasticDocumentMissing(NodeElementInterface|RelationElementInterface $element, FragmentGroup $fragmentGroup, string $verb): bool
    {
        $elasticFragment = $fragmentGroup->getElasticFragment();
        $index = $this->requireString($elasticFragment->getIndex(), 'elasticsearch index');
        $identifier = $this->requireString($elasticFragment->getIdentifier(), 'elasticsearch document identifier');
        if (null !== $this->elasticEntityManager->getOneByIdentifier($index, $identifier)) {
            return false;
        }
        $this->logger->notice(sprintf(
            "To be %s element with id '%s' does not have an Elasticsearch document.",
            $verb,
            $element->getId()?->toString() ?? 'null'
        ));

        return true;
    }

    /**
     * Loads many elements with one Neo4j query and one MongoDB query per type instead of one of each per element.
     * Elements which don't exist are left out, the order of $ids is kept.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     *
     * @param Uuid[] $ids
     *
     * @return list<NodeElementInterface|RelationElementInterface>
     */
    public function getElements(array $ids): array
    {
        $nodeIdsByLabel = [];
        $relationIdsByType = [];
        foreach ($this->elementTypeService->resolveMany($ids) as $rawId => $resolved) {
            if (null === $resolved) {
                continue;
            }
            if ($resolved->isNode()) {
                $nodeIdsByLabel[$resolved->getType()][] = $rawId;
            } else {
                $relationIdsByType[$resolved->getType()][] = $rawId;
            }
        }

        /** @var array<string, NodeElementInterface|RelationElementInterface> $elementsById */
        $elementsById = [];
        foreach ($nodeIdsByLabel as $label => $rawIds) {
            $documents = $this->getMongoDocuments($label, $rawIds);
            $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf('UNWIND $ids AS id MATCH (node:%s {id: id}) RETURN node', CypherHelper::escapeIdentifier($label)),
                ['ids' => $rawIds]
            ));
            foreach ($res as $row) {
                $rawNode = $row->get('node');
                if (!($rawNode instanceof Node)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property node as Node, not %s.', get_debug_type($rawNode))); // @codeCoverageIgnore
                }
                $rawId = $this->requireString($rawNode->getProperty('id'), 'node id');
                $node = $this->elementDefragmentizeService->defragmentize($this->neo4jClientHelper->getNodeFromLaudisNode($rawNode), $documents[$rawId] ?? null);
                if ($node instanceof NodeElementInterface) {
                    $elementsById[$rawId] = $node;
                }
            }
        }
        foreach ($relationIdsByType as $type => $rawIds) {
            $documents = $this->getMongoDocuments($type, $rawIds);
            $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf('UNWIND $ids AS id MATCH (startNode)-[relation:%s {id: id}]->(endNode) RETURN startNode, relation, endNode', CypherHelper::escapeIdentifier($type)),
                ['ids' => $rawIds]
            ));
            foreach ($res as $row) {
                $rawRelation = $row->get('relation');
                $rawStartNode = $row->get('startNode');
                $rawEndNode = $row->get('endNode');
                if (!($rawRelation instanceof Relationship) || !($rawStartNode instanceof Node) || !($rawEndNode instanceof Node)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected cypher response to return properties relation as Relationship, startNode and endNode as Node.'); // @codeCoverageIgnore
                }
                $rawId = $this->requireString($rawRelation->getProperty('id'), 'relation id');
                $relation = $this->elementDefragmentizeService->defragmentize(
                    $this->neo4jClientHelper->getRelationFromLaudisRelation($rawRelation, $rawStartNode, $rawEndNode),
                    $documents[$rawId] ?? null
                );
                if ($relation instanceof RelationElementInterface) {
                    $elementsById[$rawId] = $relation;
                }
            }
        }

        $elements = [];
        foreach ($ids as $id) {
            if (isset($elementsById[$id->toString()])) {
                $elements[] = $elementsById[$id->toString()];
            }
        }

        return $elements;
    }

    /**
     * @param list<string> $rawIds
     *
     * @return array<string, DocumentInterface> by identifier
     */
    public function getMongoDocuments(string $collection, array $rawIds): array
    {
        $cursor = $this->mongoEntityManager->getClient()
            ->selectDatabase((string) $this->mongoEntityManager->getDatabase())
            ->selectCollection($collection)
            ->find(['_id' => ['$in' => $rawIds]]);
        $documents = [];
        foreach ($cursor as $result) {
            if (!($result instanceof BSONDocument)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected mongo to return BSON documents, not %s.', get_debug_type($result))); // @codeCoverageIgnore
            }
            /** @var array<string, mixed> $properties */
            $properties = $result->getArrayCopy();
            unset($properties['_id']);
            $identifier = $this->requireString($result->offsetGet('_id'), 'mongo document identifier');
            $documents[$identifier] = (new Document())
                ->addProperties($properties)
                ->setIdentifier($identifier)
                ->setCollection($collection);
        }

        return $documents;
    }

    public function getElement(Uuid $id): NodeElementInterface|RelationElementInterface|null
    {
        $resolved = $this->elementTypeService->resolve($id);
        if (null === $resolved) {
            return null;
        }

        return $resolved->isNode() ? $this->getNode($id) : $this->getRelation($id);
    }

    public function elementExists(Uuid $id): bool
    {
        return $this->elementTypeService->elementExists($id);
    }

    public function getElementOrFail(Uuid $id): NodeElementInterface|RelationElementInterface
    {
        $element = $this->getElement($id);
        if (null === $element) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        return $element;
    }

    public function getNode(Uuid $id): ?NodeElementInterface
    {
        $label = $this->elementTypeService->resolveNodeLabel($id);
        if (null === $label) {
            return null;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                sprintf('MATCH (node:%s {id: $id}) RETURN node', CypherHelper::escapeIdentifier($label)),
                [
                    'id' => $id->toString(),
                ]
            )
        );
        try {
            $rawNode = $res->first()->get('node');
            if (!($rawNode instanceof Node)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property node as Node, not %s.', get_debug_type($rawNode))); // @codeCoverageIgnore
            }
            $cypherFragment = $this->neo4jClientHelper->getNodeFromLaudisNode($rawNode);
        } catch (OutOfBoundsException $e) {
            return null;
        }
        $documentFragment = $this->mongoEntityManager->getOneByIdentifier($cypherFragment->getLabels()[0], $id->toString());

        $node = $this->elementDefragmentizeService->defragmentize($cypherFragment, $documentFragment);
        if (!($node instanceof NodeElementInterface)) {
            return null;
        }

        return $node;
    }

    public function getRelation(Uuid $id): ?RelationElementInterface
    {
        $relationType = $this->elementTypeService->resolveRelationType($id);
        if (null === $relationType) {
            return null;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                sprintf('MATCH (startNode)-[relation:%s {id: $id}]->(endNode) RETURN startNode, relation, endNode', CypherHelper::escapeIdentifier($relationType)),
                [
                    'id' => $id->toString(),
                ]
            )
        );
        try {
            $rawRelation = $res->first()->get('relation');
            if (!($rawRelation instanceof Relationship)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property relation as Relationship, not %s.', get_debug_type($rawRelation))); // @codeCoverageIgnore
            }
            $rawStartNode = $res->first()->get('startNode');
            if (!($rawStartNode instanceof Node)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property startNode as Node, not %s.', get_debug_type($rawStartNode))); // @codeCoverageIgnore
            }
            $rawEndNode = $res->first()->get('endNode');
            if (!($rawEndNode instanceof Node)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property endNode as Node, not %s.', get_debug_type($rawEndNode))); // @codeCoverageIgnore
            }
            $cypherFragment = $this->neo4jClientHelper->getRelationFromLaudisRelation(
                $rawRelation,
                $rawStartNode,
                $rawEndNode
            );
        } catch (OutOfBoundsException $e) {
            return null;
        }
        $type = $cypherFragment->getType();
        if (null === $type) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to get relationship type.');
        }
        $documentFragment = $this->mongoEntityManager->getOneByIdentifier($type, $id->toString());

        $relation = $this->elementDefragmentizeService->defragmentize($cypherFragment, $documentFragment);
        if (!($relation instanceof RelationElementInterface)) {
            return null;
        }

        return $relation;
    }
}
