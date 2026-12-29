<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\ProblemJsonException;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\ExternalId\ExternalIdPropertyHelper;
use App\Service\Rendition\RenditionService;
use App\Service\Schema\TypeWriteLockService;
use App\Service\StorageService;
use App\Service\UpdateElementFromRawDataService;
use App\Type\RelationElement;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * Lets an element take the place of another one: its relations are re-created on the element which stays, with new ids
 * and their old properties, and the custom properties of both are merged.
 */
class WebDavTakeoverService
{
    /**
     * Properties which the API manages itself, and `name`, which the destination of a move decides.
     */
    private const array INTERNAL_PROPERTIES = ['id', 'type', 'createdAt', 'createdBy', 'updatedAt', 'updatedBy', 'file', 'hasFile', 'name'];

    /**
     * @var list<array{0: FileOperation, 1: FileOperation}>
     */
    private array $copiedFiles = [];

    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private UpdateElementFromRawDataService $updateElementFromRawDataService,
        private WebDavMoveRepository $repository,
        private StorageService $storageService,
        private TypeWriteLockService $typeWriteLockService,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomProperties(NodeElementInterface|RelationElementInterface $element): array
    {
        return array_filter(
            $element->getProperties(),
            static fn (string $key): bool => !in_array($key, self::INTERNAL_PROPERTIES, true) && !str_starts_with($key, '_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Sets the new name and adds the custom properties of the replaced element, the ones of the element win. If the
     * result is not valid for the element, only the name is set. Nothing is written yet.
     *
     * @return bool whether the element has changed
     */
    public function mergeProperties(NodeElementInterface $element, NodeElementInterface $replaced, ?string $newName): bool
    {
        $name = null === $newName ? [] : ['name' => $newName];
        $additions = array_diff_key($this->getCustomProperties($replaced), $element->getProperties());
        if ([] !== $additions) {
            try {
                $this->updateElementFromRawDataService->updateElementFromRawData($element, $additions + $name);

                return true;
            } catch (ProblemJsonException) {
                // the combination is not valid, the element keeps its own properties
            }
        }
        if ([] === $name) {
            return false;
        }
        $this->updateElementFromRawDataService->updateElementFromRawData($element, $name);

        return true;
    }

    /**
     * The relations which the replaced element hands over, as new relations of the element which stays. Their files are
     * copied, nothing else is written yet; the relations are neither validated again nor changed.
     *
     * @param Uuid $sourceParentId the folder which the element leaves
     *
     * @return list<RelationElementInterface>
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function copyRelations(Uuid $elementId, Uuid $replacedId, Uuid $sourceParentId, int $limit): array
    {
        // asked directly and not read from the relations of the element, which may be more than the limit
        $ownerIds = array_flip(array_map(strval(...), $this->repository->getOwnerIds($elementId)));
        // its `OWNS` relation from the folder which it leaves is about to be removed
        unset($ownerIds[$sourceParentId->toString()]);
        $childIds = array_flip(array_map(strval(...), $this->repository->getChildIds($elementId)));
        $hasState = $this->repository->hasState($elementId);

        $copies = [];
        foreach ($this->repository->getRelationIds($replacedId, $limit) as $relationId) {
            $relation = $this->elementManager->getRelation($relationId);
            $type = $relation?->getType();
            $start = $relation?->getStart();
            $end = $relation?->getEnd();
            if (null === $relation || null === $type || null === $start || null === $end) {
                continue;
            }
            $newStart = $start->toString() === $replacedId->toString() ? $elementId : $start;
            $newEnd = $end->toString() === $replacedId->toString() ? $elementId : $end;
            // a relation between both elements would become a loop of the one which stays
            if ($start->toString() !== $end->toString() && $newStart->toString() === $newEnd->toString()) {
                continue;
            }
            $isKnownOwner = $newEnd === $elementId && isset($ownerIds[$newStart->toString()]);
            $isKnownChild = $newStart === $elementId && isset($childIds[$newEnd->toString()]);
            if ('OWNS' === $type && ($isKnownOwner || $isKnownChild)) {
                continue;
            }
            if ('HAS_STATE' === $type && $hasState && $newStart === $elementId) {
                continue;
            }
            $this->typeWriteLockService->assertNotLocked($type);
            $copies[] = $this->copyRelation($relation, $type, $newStart, $newEnd);
        }

        return $copies;
    }

    /**
     * A new relation with the custom properties of the given one, and its file if it has one.
     */
    public function copyRelation(RelationElementInterface $relation, string $type, Uuid $start, Uuid $end, bool $keepMetadata = true): RelationElement
    {
        /** @var array<string, mixed> $properties */
        $properties = $keepMetadata ? $relation->getProperties() : $this->getCustomProperties($relation);
        // renditions are objects of the original element, the copy gets its own ones on demand
        // the external id belongs to the original element
        unset($properties['id'], $properties[RenditionService::PROPERTY], $properties[ExternalIdPropertyHelper::PROPERTY]);
        if (!$keepMetadata) {
            $name = $relation->hasProperty('name') ? ['name' => $relation->getProperty('name')] : [];
            $properties += $name;
            if ($this->elementService->hasFile($relation)) {
                /** @psalm-suppress MixedAssignment */
                $properties['file'] = $relation->getProperty('file');
                $properties['hasFile'] = true;
            }
        }
        $id = Uuid::generate();
        $copy = new RelationElement();
        $copy->addProperties($properties);
        $copy->setId($id);
        $copy->setType($type);
        $copy->setStart($start);
        $copy->setEnd($end);
        if ($this->elementService->hasFile($relation)) {
            $bucket = $this->emberNexusConfiguration->getFileS3StorageBucket();
            $extension = $this->elementService->getFileNameExtension($relation);
            $this->copiedFiles[] = [
                new FileOperation($bucket, $this->storageService->getStorageBucketKey($this->elementService->getElementId($relation), $extension)),
                new FileOperation($bucket, $this->storageService->getStorageBucketKey($id, $extension)),
            ];
        }

        return $copy;
    }

    /**
     * @return list<array{0: FileOperation, 1: FileOperation}> source and target of the files of the copied relations,
     *                                                         since the last call
     */
    public function takeFileCopies(): array
    {
        $copies = $this->copiedFiles;
        $this->copiedFiles = [];

        return $copies;
    }
}
