<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\S3\MergeFileChunksOperationInterface;
use App\Contract\UploadInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Exception\Client400BadContentException;
use App\Exception\QueueConsumerStopException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Security\AuthProvider;
use App\Service\Schema\SchemaFileRuleService;
use App\Type\FileHashAlgorithm;
use App\Type\RabbitMQQueueType;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\Core\Exception\Http\ServerException;
use HashContext;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Turns a completed upload into the file of its target element. Merging the chunks of a big file takes long, so it is
 * split into two steps: {@see self::scheduleFinalization()} runs within the request which completes the upload and
 * only does what is cheap (size, consistency and digest checks), {@see self::finalize()} runs in the background, merges
 * the chunks and keeps a short-lived record of the outcome.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class UploadFinalizationService
{
    public const string ERROR_FILE_CREATION_FAILED = 'The file could not be created from the uploaded chunks, please restart the upload.';

    public function __construct(
        private ElementManager $elementManager,
        private EventDispatcherInterface $eventDispatcher,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private UploadService $uploadService,
        private UploadFactory $uploadFactory,
        private DigestService $digestService,
        private FileSizeLimitService $fileSizeLimitService,
        private LoggerInterface $logger,
        private ElementFileDeletionService $elementFileDeletionService,
        private IncrementalHashService $incrementalHashService,
        private ElementService $elementService,
        private FileCreationLockService $fileCreationLockService,
        private QueueService $queueService,
        private AuthProvider $authProvider,
        private SchemaFileRuleService $schemaFileRuleService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    /**
     * Verifies what is known without touching the stored chunks and hands the merge over to the background. A verdict
     * about the upload as a whole (size limit, inconsistent state, digest) deletes the upload, since nothing is left
     * to resume. If the hand-over itself fails (e.g. the queue being unreachable), the upload is put back to
     * unfinalized, so that the client can complete it again with a `PATCH`.
     *
     * @param HashContext $hashContext           hash of the whole uploaded file, including the completing chunk
     * @param string|null $reprDigestHeaderValue `Repr-Digest` header of the request which completed the upload; it
     *                                           describes the whole file, unlike `Content-Digest`, which only describes
     *                                           the body of the last request and is therefore not used here
     *
     * @return UploadInterface the upload in state `finalizing`
     */
    public function scheduleFinalization(UploadInterface $upload, HashContext $hashContext, ?string $reprDigestHeaderValue = null): UploadInterface
    {
        // serialized first, the final hash can not be continued; the worker derives the hash from this state
        $hashState = $this->incrementalHashService->serializeContextForStorage($hashContext);
        $hash = $this->incrementalHashService->finalize($hashContext);

        $mergeFileChunksOperation = $this->s3OperationFactory->createMergeFileOperationFromUpload($upload);

        $element = $this->elementManager->getElementOrFail($upload->getUploadTarget());

        try {
            $this->fileSizeLimitService->assertWithinMaxFileSize($upload->getUploadOffset());
            $this->schemaFileRuleService->assertSizeAllowed($element, $upload->getUploadOffset());
        } catch (Client400BadContentException $exception) {
            $this->discardUpload($upload, $mergeFileChunksOperation);

            throw $exception;
        }

        // the stored chunks must add up to the offset which was hashed, otherwise the merged file can not be the upload
        $chunksContentLength = $this->s3Service->getChunksContentLength($mergeFileChunksOperation);
        if ($chunksContentLength !== $upload->getUploadOffset()) {
            $this->logger->error(sprintf(
                'Upload %s is inconsistent: stored chunks have %s bytes, but the upload offset is %d bytes, deleting it.',
                $upload->getId()->toString(),
                $chunksContentLength ?? 'an unknown number of',
                $upload->getUploadOffset()
            ));
            $this->discardUpload($upload, $mergeFileChunksOperation);

            throw $this->client409ConflictExceptionFactory->createFromDetail('Upload state is inconsistent and was deleted, please restart the upload.');
        }

        if (null !== $reprDigestHeaderValue) {
            try {
                $this->verifyReprDigest($reprDigestHeaderValue, $hash);
            } catch (Client400BadContentException $exception) {
                $this->discardUpload($upload, $mergeFileChunksOperation);

                throw $exception;
            }
        }

        // the mime type is detected from the first chunk, like the merge does. The allowed mime types of the schema are
        // checked here as well, as the first chunk can arrive after the creation of the upload, which then could not
        // check them; the rules of the schema see the whole file
        try {
            $mimeType = $this->s3Service->getMimeTypeFromMergeFileChunksOperation($mergeFileChunksOperation);
            $this->schemaFileRuleService->assertMimeTypeAllowed($element, $mimeType);
            $this->schemaFileRuleService->assertRulesAllowFile($element, $upload->getUploadOffset(), $mimeType, $upload->getExtension(), $hash);
        } catch (Client400BadContentException $exception) {
            $this->discardUpload($upload, $mergeFileChunksOperation);

            throw $exception;
        }

        if (!$this->uploadService->markUploadAsFinalizing($upload, $hashState)) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Upload was modified by another request while it was completed, please check the upload and retry.');
        }

        try {
            $this->queueService->publishEvent(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, ['uploadId' => $upload->getId()->toString()]);
        } catch (Throwable $throwable) {
            $this->markUploadAsUnfinalized($upload, $hashState);

            throw $throwable;
        }

        return $this->uploadFactory->markUploadAsFinalizing($upload, $hashState);
    }

    /**
     * Creates the file of the upload target from the chunks of the upload; called by the queue worker. Does nothing if
     * the upload does not exist anymore or is not being finalized, which makes redelivered messages harmless.
     *
     * A verdict about the upload (the target changed, the digest of the merged data does not fit) marks the upload as
     * failed and returns normally. Any other failure (e.g. S3 or the database being unreachable) is rethrown, so that
     * the worker retries; {@see self::markUploadAsFailedAfterGivingUp()} is called once it stops retrying. If the storage can not be reached, the worker is asked to stop instead ({@see QueueConsumerStopException}): that is not a failed try of the upload, and every other upload would fail the same way.
     */
    public function finalize(Uuid $uploadId): void
    {
        try {
            $this->finalizeUpload($uploadId);
        } catch (Throwable $throwable) {
            // a failed flush leaves its writes queued, which would make every later write of this worker fail as well
            $this->elementManager->clear();
            if ($this->isStorageUnavailable($throwable)) {
                // the upload stays finalizing, this is not a failed try of it
                throw new QueueConsumerStopException(sprintf('The storage is unavailable: %s', $throwable->getMessage()), previous: $throwable);
            }

            throw $throwable;
        }
    }

    private function finalizeUpload(Uuid $uploadId): void
    {
        $uploadElement = $this->elementManager->getElement($uploadId);
        if (null === $uploadElement) {
            return;
        }
        $upload = $this->uploadFactory->createUploadFromElement($uploadElement);
        if (UploadFinalizationState::FINALIZING !== $upload->getFinalizationState()) {
            return;
        }

        // events and `updatedBy` of the written element are attributed to the user who completed the upload
        $this->authProvider->setUserAndToken($upload->getUploadOwner());

        $hashState = $upload->getHashState();
        if (null === $hashState) {
            $this->logger->error(sprintf('Upload %s has no hash state, failing it.', $upload->getId()->toString()));
            $this->failUpload($upload, self::ERROR_FILE_CREATION_FAILED);

            return;
        }
        $hash = $this->incrementalHashService->finalize($this->incrementalHashService->unserializeContextFromStorage($hashState));

        $element = $this->elementManager->getElement($upload->getUploadTarget());
        if (null === $element) {
            $this->failUpload($upload, 'The target of the upload does not exist anymore.');

            return;
        }
        $mergeFileChunksOperation = $this->s3OperationFactory->createMergeFileOperationFromUpload($upload);

        // the same lock POST /{id}/file uses, so the merge and property write below can not race a concurrent file
        // creation for the same element; a PUT is not affected, its overwrite is intentionally lock-free
        $lockToken = $this->fileCreationLockService->acquire($upload->getUploadTarget());
        if (null === $lockToken) {
            $this->failUpload($upload, sprintf("Another request is currently creating the file of element with id '%s', please restart the upload.", $upload->getUploadTarget()->toString()));

            return;
        }

        try {
            if ($this->isFileOfUploadAlreadyStored($element, $hash)) {
                // a previous attempt wrote the file but was interrupted before the upload was marked as finalized
                $this->finishSuccessfulFinalization($upload, $mergeFileChunksOperation, false);

                return;
            }

            // re-checked as tightly as possible before the merge: something else may have created a file for the
            // target while this upload was waiting. An upload which already replaces an existing file (started by PUT)
            // is expected to still find hasFile === true, so it is not checked here.
            if (!$upload->targetHadFileAtCreation() && $this->elementService->hasFile($element)) {
                $this->failUpload($upload, sprintf("Element with id '%s' already has an associated file, please restart the upload.", $upload->getUploadTarget()->toString()));

                return;
            }

            $mergedContentLength = $this->s3Service->mergeFileChunks($mergeFileChunksOperation);
            $mergedMimeType = $this->s3Service->getMimeTypeFromMergeFileChunksOperation($mergeFileChunksOperation);

            $element->addProperty('file', [
                'contentLength' => $mergedContentLength,
                'extension' => $upload->getExtension(),
                'mimeType' => $mergedMimeType,
                'hash' => [
                    FileHashAlgorithm::SHA_256->value => $hash,
                ],
            ]);
            $element->addProperty('hasFile', true);
            $this->elementManager->merge($element);
            $this->elementManager->flush();
        } finally {
            $this->fileCreationLockService->release($upload->getUploadTarget(), $lockToken);
        }

        $this->finishSuccessfulFinalization($upload, $mergeFileChunksOperation, true);
    }

    /**
     * Last resort once the worker stopped retrying: the upload can not be finalized, so it is marked as failed and its
     * chunks are removed.
     */
    public function markUploadAsFailedAfterGivingUp(Uuid $uploadId): void
    {
        $this->elementManager->clear();
        $uploadElement = $this->elementManager->getElement($uploadId);
        if (null === $uploadElement) {
            return;
        }
        $upload = $this->uploadFactory->createUploadFromElement($uploadElement);
        if (UploadFinalizationState::FINALIZING !== $upload->getFinalizationState()) {
            return;
        }
        $this->failUpload($upload, self::ERROR_FILE_CREATION_FAILED);
    }

    /**
     * Whether the failure (or one of its causes) says that the S3 server could not be reached or did not answer
     * properly: network and timeout problems, and 5xx answers.
     */
    private function isStorageUnavailable(Throwable $throwable): bool
    {
        for ($cause = $throwable; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof NetworkException || $cause instanceof ServerException || $cause instanceof TransportExceptionInterface) {
                return true;
            }
        }

        return false;
    }

    private function isFileOfUploadAlreadyStored(NodeElementInterface|RelationElementInterface $element, string $hash): bool
    {
        if (!$this->elementService->hasFile($element) || !$element->hasProperty('file')) {
            return false;
        }
        /** @psalm-suppress MixedAssignment */
        $file = $element->getProperty('file');

        return is_array($file) && is_array($file['hash'] ?? null) && ($file['hash'][FileHashAlgorithm::SHA_256->value] ?? null) === $hash;
    }

    /**
     * Each step is independent, so that one failing (e.g. the previous file) does not skip the others (e.g. the
     * chunks). Failures are only logged, since leftover upload-bucket chunks and uploads are eventually cleaned up
     * elsewhere. The file exists by now, so the upload has succeeded from the client's perspective.
     */
    private function finishSuccessfulFinalization(UploadInterface $upload, MergeFileChunksOperationInterface $mergeFileChunksOperation, bool $deletePreviousFile): void
    {
        // only after the flush the element points to the merged object, so the previous one can go
        if ($deletePreviousFile) {
            $this->tryCleanupStep($upload, fn () => $this->elementFileDeletionService->deletePreviousFileAfterReplace($mergeFileChunksOperation));
        }
        $this->tryCleanupStep($upload, fn () => $this->s3Service->deleteFileChunks($mergeFileChunksOperation));
        $this->tryCleanupStep($upload, fn () => $this->uploadService->markUploadAsFinalized($upload));

        $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($upload->getUploadTarget()));
    }

    private function tryCleanupStep(UploadInterface $upload, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf(
                "Upload %s finalized successfully, but a post-merge cleanup step failed: '%s'.",
                $upload->getId()->toString(),
                $throwable->getMessage()
            ));
        }
    }

    // a verdict which leaves nothing to resume: the chunks are removed and the upload is kept as a failed record
    private function failUpload(UploadInterface $upload, string $error): void
    {
        $this->logger->error(sprintf("Finalization of upload %s failed: '%s'.", $upload->getId()->toString(), $error));
        try {
            $this->s3Service->deleteFileChunks($this->s3OperationFactory->createMergeFileOperationFromUpload($upload));
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf("Unable to delete the chunks of failed upload %s: '%s'.", $upload->getId()->toString(), $throwable->getMessage()));
        }
        $this->uploadService->markUploadAsFailed($upload, $error);
    }

    // best effort, the failure which is being handled is the one which matters
    private function markUploadAsUnfinalized(UploadInterface $upload, string $hashState): void
    {
        try {
            $isUnfinalized = $this->uploadService->markUploadAsUnfinalized($upload, $hashState);
            if (!$isUnfinalized) {
                $this->logger->error(sprintf('Unable to put upload %s back to unfinalized after a failed finalization, it does not exist or is not complete anymore.', $upload->getId()->toString()));
            }
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf('Unable to put upload %s back to unfinalized after a failed finalization: %s', $upload->getId()->toString(), $throwable->getMessage()));
        }
    }

    // a completed upload which is invalid as a whole (digest, size limit, inconsistent state) leaves nothing to resume,
    // so chunks and upload node are removed together
    private function discardUpload(UploadInterface $upload, MergeFileChunksOperationInterface $mergeFileChunksOperation): void
    {
        $this->s3Service->deleteFileChunks($mergeFileChunksOperation);
        $this->uploadService->deleteUpload($upload);
        $this->elementManager->flush();
    }

    private function verifyReprDigest(string $reprDigestHeaderValue, string $actualHash): void
    {
        $expectedHash = $this->digestService->parseSha256HexFromHeaderValue($reprDigestHeaderValue);
        if (null === $expectedHash) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Could not verify upload: 'Repr-Digest' header '%s' does not declare a supported digest algorithm; only 'sha-256' is supported.", $reprDigestHeaderValue));
        }
        if ($expectedHash !== $actualHash) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Could not verify upload: the declared digest does not match the uploaded file\'s actual content.');
        }
    }
}
