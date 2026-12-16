<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\DescendantDeletionService;
use App\Service\ElementFileDeletionService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileNameService;
use App\Service\Lock\ElementLockService;
use App\Service\OriginalTimestampWriteService;
use App\Service\S3Service;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\Schema\TypeWriteLockService;
use App\Service\StorageService;
use App\Service\UpdateElementFromRawDataService;
use App\Service\UploadService;
use App\Type\RelationElement;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use App\Type\WebDav\WebDavMoveMode;
use App\Type\WebDav\WebDavMovePlan;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Executes a planned `MOVE`. Access, locks and cycles have to be checked before, see {@see WebDavMovePlanner}.
 *
 * The stores have no common transaction, so the order is: copy files, write the graph, delete what was replaced. A
 * failure leaves copies behind rather than losing anything.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class WebDavMoveService
{
    private const string UPLOAD_ERROR = 'The element was moved or replaced, the upload was stopped.';

    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private WebDavMoveRepository $repository,
        private WebDavTakeoverService $takeoverService,
        private UpdateElementFromRawDataService $updateElementFromRawDataService,
        private DescendantDeletionService $descendantDeletionService,
        private ElementFileDeletionService $elementFileDeletionService,
        private ElementLockService $elementLockService,
        private UploadService $uploadService,
        private S3Service $s3Service,
        private StorageService $storageService,
        private FileNameService $fileNameService,
        private SchemaFileRuleService $schemaFileRuleService,
        private TypeWriteLockService $typeWriteLockService,
        private OriginalTimestampWriteService $originalTimestampWriteService,
        private EventDispatcherInterface $eventDispatcher,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function move(WebDavMovePlan $plan): void
    {
        $this->typeWriteLockService->assertNotLocked('OWNS');
        if (WebDavMoveMode::BINARY === $plan->mode) {
            $this->replaceBinary($plan);

            return;
        }
        $sourceId = $plan->source->id;
        $element = $this->getNode($sourceId);
        $replaced = WebDavMoveMode::TAKEOVER === $plan->mode && null !== $plan->replaced ? $this->getNode($plan->replaced->id) : null;
        $removedIds = $plan->changesParent() || WebDavMoveMode::MOVE !== $plan->mode
            ? $this->repository->getOwnsRelationIds($plan->sourceParentId, $sourceId)
            : [];
        $previousFile = $this->elementService->hasFile($element) ? $this->getFileOperation($element) : null;

        // everything which can be refused happens before the first write
        $changed = false;
        if (null !== $replaced) {
            $changed = $this->takeoverService->mergeProperties($element, $replaced, $plan->newName);
        } elseif (null !== $plan->newName) {
            $this->updateElementFromRawDataService->updateElementFromRawData($element, ['name' => $plan->newName]);
            $changed = true;
        }
        // where the file is copied from and to if its extension changes
        $fileChange = null;
        if (null !== $plan->newName && null !== $previousFile) {
            $newFile = $this->changeExtension($element, $plan->newName);
            $fileChange = null === $newFile ? null : [$previousFile, $newFile];
        }
        $newRelations = [];
        if (null !== $replaced) {
            $newRelations = $this->takeoverService->copyRelations($sourceId, $this->elementService->getElementId($replaced), $plan->sourceParentId, WebDavMovePlanner::MAX_TAKEN_OVER_RELATIONS);
        } elseif (WebDavMoveMode::MOVE === $plan->mode && $plan->changesParent()
            && [] === $this->repository->getOwnsRelationIds($plan->targetParentId, $sourceId)) {
            $newRelations = [$this->createOwnsRelation($plan, $removedIds)];
        }

        $this->uploadService->failUnfinishedUploadsTargeting($sourceId, self::UPLOAD_ERROR);
        foreach ($this->takeoverService->takeFileCopies() as [$source, $target]) {
            $this->s3Service->copyFile($source, $target);
        }
        if (null !== $fileChange) {
            $this->s3Service->copyFile(...$fileChange);
        }

        $this->originalTimestampWriteService->run(function () use ($newRelations, $removedIds, $element, $changed): void {
            foreach ($newRelations as $relation) {
                $this->elementManager->create($relation);
            }
            if ($changed) {
                $this->elementManager->merge($element);
            }
            foreach ($removedIds as $relationId) {
                $relation = $this->elementManager->getRelation($relationId);
                if (null !== $relation) {
                    $this->elementManager->delete($relation);
                }
            }
            $this->elementManager->flush();
        });

        if (null !== $fileChange) {
            $this->elementFileDeletionService->deleteFile($fileChange[0], $sourceId);
            $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($sourceId));
        }
        if (null !== $replaced) {
            $replacedId = $this->elementService->getElementId($replaced);
            // loaded again, its relations have been copied and are deleted together with it
            $this->descendantDeletionService->deleteElement($this->getNode($replacedId));
            $this->elementLockService->removeAll($replacedId);
        }
    }

    /**
     * A file replaces the binary of an implicit file, like a `PUT` of its content would. The file itself is deleted, unless
     * it has something which would be lost with it; then it is only removed from the folder, if another one owns it.
     */
    private function replaceBinary(WebDavMovePlan $plan): void
    {
        if (null === $plan->replaced) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected an element to be replaced.');
        }
        $sourceId = $plan->source->id;
        $targetId = $plan->replaced->id;
        $source = $this->getNode($sourceId);
        $target = $this->getNode($targetId);
        $file = $source->getProperty('file');
        if (!is_array($file)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected the element to have a file.');
        }
        $extension = $this->fileNameService->getExtensionFromFileName($plan->replaced->segment);
        if ('' === $extension) {
            $extension = $this->elementService->getFileNameExtension($this->elementService->hasFile($target) ? $target : $source);
        }
        $file['extension'] = $extension;

        $this->schemaFileRuleService->assertFilesEnabled($target);
        $this->assertFileAllowed($target, $file);

        $sourceFile = $this->getFileOperation($source);
        $previousFile = $this->elementService->hasFile($target) ? $this->getFileOperation($target) : null;
        $newFile = $this->createFileOperation($targetId, $extension);
        $removedIds = $this->repository->getOwnsRelationIds($plan->sourceParentId, $sourceId);
        // an element which is only removed from the folder has to stay reachable through another owner
        if (!$plan->deletesSource && 1 >= count($this->repository->getOwnerIds($sourceId))) {
            throw $this->client409ConflictExceptionFactory->createFromDetail("The file has properties or relations which would be lost, and no other folder which keeps it, so it can't replace the binary of the destination.");
        }

        $this->uploadService->failUnfinishedUploadsTargeting($sourceId, self::UPLOAD_ERROR);
        $this->uploadService->failUnfinishedUploadsTargeting($targetId, self::UPLOAD_ERROR);
        $this->s3Service->copyFile($sourceFile, $newFile);

        $target->addProperty('file', $file);
        $target->addProperty('hasFile', true);
        $this->elementManager->merge($target);
        $this->elementManager->flush();
        if (null !== $previousFile && $previousFile->getKey() !== $newFile->getKey()) {
            $this->elementFileDeletionService->deleteFile($previousFile, $targetId);
        }
        $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($targetId));

        if ($plan->deletesSource) {
            $this->descendantDeletionService->deleteElement($this->getNode($sourceId));
            $this->elementLockService->removeAll($sourceId);

            return;
        }
        foreach ($removedIds as $relationId) {
            $relation = $this->elementManager->getRelation($relationId);
            if (null !== $relation) {
                $this->elementManager->delete($relation);
            }
        }
        $this->elementManager->flush();
    }

    /**
     * The `OWNS` relation from the new parent is a new one, only the custom properties of the old one are kept.
     *
     * @param list<Uuid> $removedIds
     */
    private function createOwnsRelation(WebDavMovePlan $plan, array $removedIds): RelationElement
    {
        $previous = [] === $removedIds ? null : $this->elementManager->getRelation($removedIds[0]);
        if (null !== $previous) {
            return $this->takeoverService->copyRelation($previous, 'OWNS', $plan->targetParentId, $plan->source->id, false);
        }
        $relation = new RelationElement();
        $relation->setId(Uuid::generate());
        $relation->setType('OWNS');
        $relation->setStart($plan->targetParentId);
        $relation->setEnd($plan->source->id);

        return $relation;
    }

    /**
     * The extension follows the new name, a name without one keeps it.
     *
     * @return FileOperation|null where the file has to be copied to, null if the extension stays
     */
    private function changeExtension(NodeElementInterface $element, string $newName): ?FileOperation
    {
        $extension = $this->fileNameService->getExtensionFromFileName($newName);
        $file = $element->getProperty('file');
        if ('' === $extension || !is_array($file) || $extension === $this->elementService->getFileNameExtension($element)) {
            return null;
        }
        $file['extension'] = $extension;
        $this->assertFileAllowed($element, $file);
        $element->addProperty('file', $file);

        return $this->createFileOperation($this->elementService->getElementId($element), $extension);
    }

    /**
     * @param array<array-key, mixed> $file
     */
    private function assertFileAllowed(NodeElementInterface|RelationElementInterface $element, array $file): void
    {
        /** @var array{contentLength?: int, mimeType?: string, extension?: string, hash?: array{sha256?: string}} $file */
        $size = $file['contentLength'] ?? 0;
        $mimeType = $file['mimeType'] ?? 'application/octet-stream';
        $extension = $file['extension'] ?? '';
        $hash = $file['hash']['sha256'] ?? '';
        $this->schemaFileRuleService->assertSizeAllowed($element, $size);
        $this->schemaFileRuleService->assertMimeTypeAllowed($element, $mimeType);
        $this->schemaFileRuleService->assertRulesAllowFile($element, $size, $mimeType, $extension, $hash);
    }

    private function getFileOperation(NodeElementInterface $element): FileOperation
    {
        return $this->createFileOperation($this->elementService->getElementId($element), $this->elementService->getFileNameExtension($element));
    }

    private function createFileOperation(Uuid $elementId, string $extension): FileOperation
    {
        return new FileOperation(
            $this->emberNexusConfiguration->getFileS3StorageBucket(),
            $this->storageService->getStorageBucketKey($elementId, $extension)
        );
    }

    private function getNode(Uuid $id): NodeElementInterface
    {
        $node = $this->elementManager->getNode($id);
        if (null === $node) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected element '%s' to be a node.", $id->toString()));
        }

        return $node;
    }
}
