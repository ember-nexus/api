<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\UploadInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Helper\CypherHelper;
use App\Type\NodeElement;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use DateInterval;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use Laudis\Neo4j\Databags\Statement;
use Safe\DateTime;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Tuupola\Base58;

class UploadService
{
    public function __construct(
        private ElementManager $elementManager,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private UploadFactory $uploadFactory,
        private CypherEntityManager $cypherEntityManager,
        private DeletionService $deletionService,
        private ElementTypeService $elementTypeService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private UploadLockService $uploadLockService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Every attempt to upload a chunk generates its own id (base58 of 128 random bits, like tokens), so that concurrent attempts for the same chunk index can
     * never overwrite each other's object; the id of the accepted attempt is stored on the `Upload` element.
     */
    public function generateUploadChunkId(): string
    {
        return (new Base58())->encode(random_bytes(16));
    }

    public function mergeUploadElement(UploadInterface $upload): void
    {
        $element = $this->elementManager->getElement($upload->getId());
        if (null !== $element) {
            if (!($element instanceof NodeElementInterface)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected upload element to be a node, received %s.', get_debug_type($element)));
            }
            if ('Upload' !== $element->getLabel()) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Expected upload element to be of type 'Upload', not '%s'.", $element->getLabel() ?? 'null'));
            }
        } else {
            $element = (new NodeElement())
                ->setId($upload->getId())
                ->setLabel('Upload');
        }

        $element->addProperty('uploadLength', $upload->getUploadLength());
        $element->addProperty('uploadOffset', $upload->getUploadOffset());
        $element->addProperty('uploadComplete', $upload->isUploadComplete());
        $element->addProperty('uploadTarget', $upload->getUploadTarget()->toString());
        // the list itself is stored in MongoDB, only the last id is a graph property, see appendChunkIfOffsetMatches()
        $element->addProperty('chunkIds', $upload->getChunkIds());
        $element->addProperty('lastChunkId', $upload->getLastChunkId());
        $element->addProperty('uploadOwner', $upload->getUploadOwner()->toString());
        $element->addProperty('extension', $upload->getExtension());
        $element->addProperty('expires', $upload->getExpires());
        $element->addProperty('hashState', $upload->getHashState());
        $element->addProperty('targetHadFileAtCreation', $upload->targetHadFileAtCreation());
        $element->addProperty('finalizationState', $upload->getFinalizationState()?->value);
        $element->addProperty('finalizationError', $upload->getFinalizationError());

        $this->elementManager->merge($element);
    }

    /**
     * Compare-and-set on `uploadOffset` and `lastChunkId` (the only graph properties of the chunk list): appends
     * the chunk of $next only if the stored upload is still incomplete and in the state of $expected, i.e. no other
     * request appended a chunk in the meantime. Returns false if the upload was modified concurrently.
     */
    public function appendChunkIfOffsetMatches(UploadInterface $expected, UploadInterface $next): bool
    {
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (u:Upload {id: $id}) WHERE u.uploadOffset = $expectedOffset AND coalesce(u.lastChunkId, "") = $expectedLastChunkId AND u.uploadComplete = false '.
            'SET u.uploadOffset = $uploadOffset, u.uploadComplete = $uploadComplete, u.lastChunkId = $lastChunkId, u.hashState = $hashState '.
            'RETURN u.id',
            [
                'id' => $expected->getId()->toString(),
                'expectedOffset' => $expected->getUploadOffset(),
                'expectedLastChunkId' => $expected->getLastChunkId() ?? '',
                'uploadOffset' => $next->getUploadOffset(),
                'uploadComplete' => $next->isUploadComplete(),
                'lastChunkId' => $next->getLastChunkId(),
                'hashState' => $next->getHashState(),
            ]
        ));
        if (0 === $queryResult->count()) {
            return false;
        }

        $this->mergeUploadElement($next);
        $this->elementManager->flush();

        return true;
    }

    /**
     * Compare-and-set from completed to finalizing, storing the hash state which includes the last chunk; the
     * finalization worker derives the hash of the whole file from it. Only touches the graph. Returns false if the
     * upload does not exist, is not complete or is already being finalized.
     */
    public function markUploadAsFinalizing(UploadInterface $upload, string $hashState): bool
    {
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (u:Upload {id: $id}) WHERE u.uploadComplete = true AND u.finalizationState IS NULL '.
            'SET u.finalizationState = $finalizationState, u.hashState = $hashState '.
            'RETURN u.id',
            [
                'id' => $upload->getId()->toString(),
                'finalizationState' => UploadFinalizationState::FINALIZING->value,
                'hashState' => $hashState,
            ]
        ));

        return 0 !== $queryResult->count();
    }

    /**
     * Puts a completed upload back to incomplete (e.g. after the finalization could not be scheduled) so the client
     * can complete it again; only touches the graph, since the entity manager may hold state from the failed
     * finalization. Returns false if the upload does not exist or is not complete.
     */
    public function markUploadAsUnfinalized(UploadInterface $upload, string $hashState): bool
    {
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (u:Upload {id: $id}) WHERE u.uploadComplete = true '.
            'SET u.uploadComplete = false, u.finalizationState = null, u.hashState = $hashState '.
            'RETURN u.id',
            [
                'id' => $upload->getId()->toString(),
                'hashState' => $hashState,
            ]
        ));

        return 0 !== $queryResult->count();
    }

    /**
     * Turns the upload into a short-lived record of its outcome, see {@see UploadFactory::markUploadAsFinalized()}.
     * Flushes.
     */
    public function markUploadAsFinalized(UploadInterface $upload): void
    {
        $this->mergeUploadElement($this->uploadFactory->markUploadAsFinalized($upload, $this->getFinalizedUploadExpiration()));
        $this->elementManager->flush();
    }

    /**
     * Flushes.
     */
    public function markUploadAsFailed(UploadInterface $upload, string $error): void
    {
        $this->mergeUploadElement($this->uploadFactory->markUploadAsFailed($upload, $this->getFinalizedUploadExpiration(), $error));
        $this->elementManager->flush();
    }

    private function getFinalizedUploadExpiration(): DateTime
    {
        return (new DateTime())->add(new DateInterval(sprintf('PT%dS', $this->emberNexusConfiguration->getFileFinishedUploadRetentionInSeconds())));
    }

    /**
     * Deletes via the shared deletion path (uploads have no relations today, so this is mostly a no-op safety net),
     * and therefore also flushes, unlike most of this class's other methods.
     */
    public function deleteUpload(UploadInterface $upload): void
    {
        $element = $this->elementManager->getElementOrFail($upload->getId());

        $this->deletionService->delete($element);
    }

    /**
     * Flushes, see {@see deleteUpload()}.
     */
    public function deleteUploadAndChunks(UploadInterface $upload): void
    {
        // chunk keys start at 1; rejected chunk attempts are not part of the upload and are deleted by their request
        foreach ($upload->getChunkIds() as $index => $chunkId) {
            $deleteChunkOperation = $this->s3OperationFactory->createFileOperationFromUpload($upload, $index + 1, $chunkId);
            $this->s3Service->deleteFile($deleteChunkOperation);
        }

        $this->deleteUpload($upload);
    }

    /**
     * Deletes uploads targeting the element (for nodes, also ones targeting attached relations, since these are
     * deleted together with the node), as `uploadTarget` is a plain property, not a relation. Must be called before
     * the element itself is deleted, since nested `flush()` calls during the element's own deletion are not
     * supported; each matched upload is flushed individually, so callers no longer need (but may keep) a flush of
     * their own right after this call.
     */
    public function deleteUploadsTargeting(Uuid $elementId): void
    {
        foreach ($this->getUploadIdsTargeting($elementId) as $uploadId) {
            $uploadElement = $this->elementManager->getElement(Uuid::fromString($uploadId));
            if (null === $uploadElement) {
                continue;
            }

            try {
                $upload = $this->uploadFactory->createUploadFromElement($uploadElement);
            } catch (Exception) {
                continue; // @codeCoverageIgnore
            }

            $this->deleteUploadAndChunks($upload);
        }
    }

    /**
     * Stops the uploads which have not finished yet and target the element, e.g. because the element was locked: their
     * chunks are deleted and they end in the state `failed` with the given error, which clients see when they ask for
     * the status of the upload. Uploads which are changed by another request at this moment are retried shortly, then
     * skipped.
     */
    public function failUnfinishedUploadsTargeting(Uuid $elementId, string $error): void
    {
        $this->failUploads($this->getUploadIdsTargeting($elementId, true), $error);
    }

    /**
     * @param callable(list<string>): list<string> $filterTargets which of the targets of unfinished uploads are affected
     */
    public function failUnfinishedUploadsOfTargets(callable $filterTargets, string $error): void
    {
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (u:Upload) WHERE u.uploadTarget IS NOT NULL AND (u.finalizationState IS NULL OR u.finalizationState = "finalizing") '.
            'RETURN u.id, u.uploadTarget',
            []
        ));
        $targetByUpload = [];
        foreach ($queryResult as $queryResultLine) {
            $uploadId = $queryResultLine['u.id'];
            $target = $queryResultLine['u.uploadTarget'];
            if (is_string($uploadId) && is_string($target)) {
                $targetByUpload[$uploadId] = $target;
            }
        }
        if ([] === $targetByUpload) {
            return;
        }
        $affected = $filterTargets(array_values(array_unique($targetByUpload)));
        $this->failUploads(array_keys(array_intersect($targetByUpload, $affected)), $error);
    }

    /**
     * @param array<string> $uploadIds
     */
    private function failUploads(array $uploadIds, string $error): void
    {
        foreach ($uploadIds as $uploadId) {
            $uploadElementId = Uuid::fromString($uploadId);
            $lockToken = null;
            for ($attempt = 0; $attempt < 50 && null === $lockToken; ++$attempt) {
                $lockToken = $this->uploadLockService->acquire($uploadElementId);
                if (null === $lockToken) {
                    usleep(20000);
                }
            }
            if (null === $lockToken) {
                continue;
            }
            try {
                $uploadElement = $this->elementManager->getElement($uploadElementId);
                if (null === $uploadElement) {
                    continue;
                }
                $upload = $this->uploadFactory->createUploadFromElement($uploadElement);
                if (true === $upload->getFinalizationState()?->isTerminal()) {
                    continue;
                }
                foreach ($upload->getChunkIds() as $index => $chunkId) {
                    $this->s3Service->deleteFile($this->s3OperationFactory->createFileOperationFromUpload($upload, $index + 1, $chunkId));
                }
                $this->markUploadAsFailed($upload, $error);
            } catch (Exception) {
                continue; // @codeCoverageIgnore
            } finally {
                $this->uploadLockService->release($uploadElementId, $lockToken);
            }
        }
    }

    /**
     * Whether an upload (e.g. a started resumable upload) currently targets the element.
     */
    public function hasUploadsTargeting(Uuid $elementId): bool
    {
        // the records of finalized and failed uploads only answer status requests, they do not block the element
        return [] !== $this->getUploadIdsTargeting($elementId, true);
    }

    /**
     * @return string[]
     */
    private function getUploadIdsTargeting(Uuid $elementId, bool $onlyUnfinished = false): array
    {
        // uploads can also target a relation of a node; those are only found for nodes, via their (typed) neighbourhood
        $nodeLabel = $this->elementTypeService->resolveNodeLabel($elementId);
        $targetsOfAttachedRelations = null === $nodeLabel
            ? ''
            : sprintf(' OR u.uploadTarget IN [(:%s {id: $elementId})-[r]-() | r.id]', CypherHelper::escapeIdentifier($nodeLabel));
        $queryResult = $this->cypherEntityManager->getClient()->runStatement(new Statement(
            'MATCH (u:Upload) '.
            'WHERE (u.uploadTarget = $elementId'.$targetsOfAttachedRelations.')'.($onlyUnfinished ? ' AND (u.finalizationState IS NULL OR u.finalizationState = "finalizing")' : '').' '.
            'RETURN DISTINCT u.id',
            [
                'elementId' => $elementId->toString(),
            ]
        ));

        $uploadIds = [];
        foreach ($queryResult as $queryResultLine) {
            $uploadId = $queryResultLine['u.id'];
            if (!is_string($uploadId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property u.id as string, not %s.', get_debug_type($uploadId))); // @codeCoverageIgnore
            }
            $uploadIds[] = $uploadId;
        }

        return $uploadIds;
    }
}
