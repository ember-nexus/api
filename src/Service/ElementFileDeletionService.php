<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\S3\FileOperationInterface;
use App\Contract\S3\MergeFileChunksOperationInterface;
use App\Contract\S3\UploadFileOperationInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\CypherHelper;
use App\Service\Rendition\RenditionService;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Psr\Log\LoggerInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Removes the files of elements which are deleted, since files live in S3 and are not removed with the element.
 *
 * Collect the file operations before the element is deleted (relations attached to a node are gone afterwards),
 * then delete the files after the element is deleted and flushed; a failing delete is only logged, leaving an
 * orphan rather than failing the request.
 */
class ElementFileDeletionService
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private CypherEntityManager $cypherEntityManager,
        private ElementTypeService $elementTypeService,
        private RenditionService $renditionService,
        private LoggerInterface $logger,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Includes the files of relations which are attached to the element, as they are deleted together with it.
     *
     * @return array<array{elementId: ?Uuid, operation: FileOperationInterface}>
     */
    public function getFileOperationsForDeletionOfElement(NodeElementInterface|RelationElementInterface $element): array
    {
        $elements = [$element];
        $elementId = $element instanceof NodeElementInterface ? $element->getId() : null;
        if (null !== $elementId) {
            foreach ($this->getIdsOfAttachedRelationsWithFile($elementId->toString()) as $relationId) {
                $elements[] = $this->elementManager->getElementOrFail(Uuid::fromString($relationId));
            }
        }

        return $this->getFileOperationsOfElements($elements);
    }

    /**
     * Like {@see getFileOperationsForDeletionOfElement()}, for elements whose attached relations are already part of
     * the list.
     *
     * @param list<NodeElementInterface|RelationElementInterface> $elements
     *
     * @return array<array{elementId: ?Uuid, operation: FileOperationInterface}>
     */
    public function getFileOperationsOfElements(array $elements): array
    {
        $fileOperations = [];
        foreach ($elements as $elementWithPossibleFile) {
            if ($this->elementService->hasFile($elementWithPossibleFile)) {
                $fileOperations[] = [
                    'elementId' => $elementWithPossibleFile->getId(),
                    'operation' => $this->s3OperationFactory->createFileOperationFromElement($elementWithPossibleFile),
                ];
            }
            // the renditions go with the element; they are no files of the element, so a missing object is not noteworthy
            foreach ($this->renditionService->getFileOperations($elementWithPossibleFile) as $renditionOperation) {
                $fileOperations[] = ['elementId' => null, 'operation' => $renditionOperation];
            }
        }

        return $fileOperations;
    }

    /**
     * @param array<array{elementId: ?Uuid, operation: FileOperationInterface}> $fileOperations
     */
    public function deleteFiles(array $fileOperations): void
    {
        foreach ($fileOperations as $fileOperation) {
            $this->deleteFile($fileOperation['operation'], $fileOperation['elementId']);
        }
    }

    /**
     * Deletes the object a replaced file was stored in before, if the new file is stored under a different key
     * (e.g. changed extension); overwrites of the same key can not be rolled back, so nothing is deleted in that
     * case. Must be called after the element was flushed and points to the new object - a failing delete is only
     * logged, never failing the request.
     */
    public function deletePreviousFileAfterReplace(UploadFileOperationInterface|MergeFileChunksOperationInterface $operation): void
    {
        $previousStorageKey = $operation->getPreviousStorageKey();
        if (null === $previousStorageKey || $previousStorageKey === $operation->getStorageKey()) {
            return;
        }
        $this->deleteFile(new FileOperation($operation->getStorageBucket(), $previousStorageKey));
    }

    /**
     * Never throws: the element (or its file reference) is already gone, so a failing S3 delete must not fail the
     * request. The remaining object is an orphan.
     */
    public function deleteFile(FileOperationInterface $fileOperation, ?Uuid $elementId = null): void
    {
        try {
            $existed = $this->s3Service->deleteFile($fileOperation);
            if (!$existed && null !== $elementId) {
                $this->logger->notice(sprintf(
                    "To be deleted element with id '%s' does not have a file in S3.",
                    $elementId->toString()
                ));
            }
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf(
                    "Unable to delete file '%s' from bucket '%s', the object stays behind as an orphan: %s",
                    $fileOperation->getKey(),
                    $fileOperation->getBucket(),
                    $throwable->getMessage()
                ),
                ['bucket' => $fileOperation->getBucket(), 'key' => $fileOperation->getKey()]
            );
        }
    }

    /**
     * @return string[]
     */
    private function getIdsOfAttachedRelationsWithFile(string $nodeId): array
    {
        $label = $this->elementTypeService->resolveNodeLabel(Uuid::fromString($nodeId));
        if (null === $label) {
            return [];
        }
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (:'.CypherHelper::escapeIdentifier($label).' {id: $nodeId})-[r]-() WHERE r.hasFile = true RETURN DISTINCT r.id',
            [
                'nodeId' => $nodeId,
            ]
        ));

        $relationIds = [];
        foreach ($queryResult as $queryResultLine) {
            $relationId = $queryResultLine['r.id'];
            if (!is_string($relationId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property r.id as string, not %s.', get_debug_type($relationId))); // @codeCoverageIgnore
            }
            $relationIds[] = $relationId;
        }

        return $relationIds;
    }
}
