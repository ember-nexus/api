<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\Request\PartialUploadRequestInterface;
use App\Contract\UploadInterface;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Helper\StreamHelper;
use App\Service\Schema\SchemaFileRuleService;
use App\Type\FileHashAlgorithm;
use HashContext;
use Symfony\Component\Stopwatch\Stopwatch;
use Throwable;

use function Safe\rewind;

/**
 * Appends the body of a `PATCH` request to an upload and, if the request completes the upload, turns it into the file
 * of its target. The caller has to hold the lock of the upload and has to pass a freshly loaded upload.
 */
class UploadAppendService
{
    private const string PROFILER_CHUNK_UPLOAD_LENGTH_CHECK = 'UploadAppendService:chunkUpload:lengthCheck';
    private const string PROFILER_CHUNK_UPLOAD_HASH_CALCULATION = 'UploadAppendService:chunkUpload:hashCalculation';
    private const string PROFILER_CHUNK_UPLOAD_S3_UPLOAD = 'UploadAppendService:chunkUpload:s3Upload';

    public function __construct(
        private UploadFactory $uploadFactory,
        private UploadService $uploadService,
        private UploadFinalizationService $uploadFinalizationService,
        private UploadChunkValidator $uploadChunkValidator,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private IncrementalHashService $incrementalHashService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private Stopwatch $stopwatch,
        private SchemaFileRuleService $schemaFileRuleService,
        private MimeTypeService $mimeTypeService,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    /**
     * Returns the upload as it is after the request; an upload which was completed by it is already finalizing,
     * its file is created in the background.
     *
     * A completing request without body finishes an upload which already has chunks without storing anything, since
     * S3 does not accept empty parts. This is also how a client retries completing an upload whose finalization
     * could not be scheduled.
     */
    public function append(UploadInterface $upload, PartialUploadRequestInterface $partialUploadRequest, ?string $reprDigestHeaderValue): UploadInterface
    {
        $this->assertUploadCanBeAppendedTo($upload);

        if ($partialUploadRequest->getUploadOffset() !== $upload->getUploadOffset()) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Offset from request does not match offset of resource.', additionalProperties: ['expectedOffset' => $upload->getUploadOffset(), 'providedOffset' => $partialUploadRequest->getUploadOffset()]);
        }

        $isFinalChunk = true === $partialUploadRequest->isUploadComplete();
        $declaredChunkLength = $partialUploadRequest->getContentLength();
        $isEmptyChunk = 0 === ($declaredChunkLength ?? $this->getBufferedContentLength($partialUploadRequest));

        if ($isEmptyChunk && !$isFinalChunk) {
            // a no-op which just reports the current state, e.g. to check the offset
            $this->closeResource($partialUploadRequest->getContent());

            return $upload;
        }

        // reject obviously invalid chunks before anything is sent to S3
        if (null !== $declaredChunkLength) {
            $this->stopwatch->start(self::PROFILER_CHUNK_UPLOAD_LENGTH_CHECK);
            $this->uploadChunkValidator->assertValidChunk($declaredChunkLength, $isFinalChunk, $upload->getUploadOffset(), $upload->getUploadLength());
            $this->stopwatch->stop(self::PROFILER_CHUNK_UPLOAD_LENGTH_CHECK);
        }

        $resource = $partialUploadRequest->getContent();
        if (0 === $upload->getUploadOffset() && !$isEmptyChunk) {
            // the first chunk, if the creation of the upload had no body: rejected before anything is sent to S3, the
            // completion of the upload checks the mime type again
            $this->assertMimeTypeAllowed($upload, $resource);
        }

        // hashed before the upload to S3
        $hashState = $upload->getHashState();
        $this->stopwatch->start(self::PROFILER_CHUNK_UPLOAD_HASH_CALCULATION);
        $hashContext = null !== $hashState
            ? $this->incrementalHashService->unserializeContextFromStorage($hashState)
            : $this->incrementalHashService->createContext(FileHashAlgorithm::SHA_256->value);
        $this->incrementalHashService->updateFromResource($hashContext, $resource);
        $this->stopwatch->stop(self::PROFILER_CHUNK_UPLOAD_HASH_CALCULATION);

        $chunkId = null;
        $chunkLength = 0;
        if ($isEmptyChunk && [] !== $upload->getChunkIds()) {
            $this->closeResource($resource);
        } else {
            // every attempt writes its own object, so that a concurrent attempt for the same chunk can not overwrite it
            $chunkId = $this->uploadService->generateUploadChunkId();
            $this->stopwatch->start(self::PROFILER_CHUNK_UPLOAD_S3_UPLOAD);
            $chunkLength = $this->s3Service->uploadFileChunk($this->s3OperationFactory->createUploadFileChunkOperationFromPartialUploadRequest($partialUploadRequest, $upload, $chunkId));
            $this->stopwatch->stop(self::PROFILER_CHUNK_UPLOAD_S3_UPLOAD);
            $this->closeResource($resource);
        }

        try {
            // the declared Content-Length was already checked before the upload, this is the authoritative check
            $this->uploadChunkValidator->assertValidChunk($chunkLength, $isFinalChunk, $upload->getUploadOffset(), $upload->getUploadLength());
            $nextUpload = $this->createNextUpload($upload, $isFinalChunk, $chunkLength, $chunkId, $hashContext);
            $this->assertOffsetUnchanged($upload, $nextUpload);
        } catch (Throwable $throwable) {
            // the chunk is not part of the upload, so nothing else references its object
            if (null !== $chunkId) {
                $this->s3Service->deleteFile($this->s3OperationFactory->createFileOperationFromUpload($upload, $upload->getAlreadyUploadedChunks() + 1, $chunkId));
            }

            throw $throwable;
        }

        if ($isFinalChunk) {
            return $this->uploadFinalizationService->scheduleFinalization($nextUpload, $hashContext, $reprDigestHeaderValue);
        }

        return $nextUpload;
    }

    /**
     * @param resource $resource
     */
    private function assertMimeTypeAllowed(UploadInterface $upload, mixed $resource): void
    {
        $element = $this->elementManager->getElementOrFail($upload->getUploadTarget());
        $this->schemaFileRuleService->assertMimeTypeAllowed($element, $this->mimeTypeService->getMimeTypeFromResource($resource));
        if (stream_get_meta_data($resource)['seekable']) {
            rewind($resource);
        }
    }

    private function assertUploadCanBeAppendedTo(UploadInterface $upload): void
    {
        // the upload is complete, its file is created (or was created, or failed) in the background
        $finalizationState = $upload->getFinalizationState();
        if (null !== $finalizationState) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("The upload was already completed (finalization state: '%s') and can not be appended to.", $finalizationState->value));
        }

        // an upload whose target had no file when it was created (i.e. started by POST) must still find none: if it
        // does, something else (e.g. a concurrent PUT) created one while this upload was in progress, and it can no
        // longer complete safely. An upload which already replaces an existing file (started by PUT) is expected to
        // still find hasFile === true, so it is not checked here; racing it further is accepted (PUT races are wanted).
        if (!$upload->targetHadFileAtCreation()) {
            $targetElement = $this->elementManager->getElementOrFail($upload->getUploadTarget());
            if ($this->elementService->hasFile($targetElement)) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Element with id '%s' already has an associated file; this upload can no longer be completed and should be discarded.", $upload->getUploadTarget()->toString()));
            }
        }
    }

    private function createNextUpload(UploadInterface $upload, bool $isFinalChunk, int $chunkLength, ?string $chunkId, HashContext $hashContext): UploadInterface
    {
        $nextUpload = $upload;
        if (null !== $chunkId) {
            // the hash state is only kept for chunks which are followed by another one, the finalization uses the hash
            // context directly
            $nextUpload = $this->uploadFactory->addNewChunkToUpload($upload, $chunkLength, $chunkId, $isFinalChunk ? null : $this->incrementalHashService->serializeContextForStorage($hashContext));
        }

        return $isFinalChunk ? $this->uploadFactory->markUploadAsComplete($nextUpload) : $nextUpload;
    }

    // defense in depth, the lock may have expired while this request was still uploading its chunk
    private function assertOffsetUnchanged(UploadInterface $upload, UploadInterface $nextUpload): void
    {
        if (!$this->uploadService->appendChunkIfOffsetMatches($upload, $nextUpload)) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Upload was modified by another request while this chunk was uploaded, please check the offset and retry.');
        }
    }

    // the request body is buffered by the request factory, so its size is known even without `Content-Length`
    private function getBufferedContentLength(PartialUploadRequestInterface $partialUploadRequest): int
    {
        return StreamHelper::getSize($partialUploadRequest->getContent());
    }

    /**
     * The S3 client may already have closed the resource while uploading it.
     *
     * @param resource $resource
     */
    private function closeResource(mixed $resource): void
    {
        /** @psalm-suppress RedundantConditionGivenDocblockType */
        if (is_resource($resource)) {
            \Safe\fclose($resource);
        }
    }
}
