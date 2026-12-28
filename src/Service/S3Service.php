<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\S3\FileOperationInterface;
use App\Contract\S3\MergeFileChunksOperationInterface;
use App\Contract\S3\S3TechnicalLimitsInterface;
use App\Contract\S3\UploadFileChunkOperationInterface;
use App\Contract\S3\UploadFileOperationInterface;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Type\S3\FileOperation;
use App\Wrapper\S3ClientWrapper;
use AsyncAws\S3\Result\GetObjectOutput;
use AsyncAws\S3\Result\ObjectExistsWaiter;
use AsyncAws\S3\S3Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Throwable;

class S3Service
{
    private const string PROFILER_MERGE_FILE_CHUNKS_CHUNK_MERGE = 'S3Service:mergeFileChunks:chunkMerge';
    private const string PROFILER_MERGE_FILE_CHUNKS_TRANSFER = 'S3Service:mergeFileChunks:transfer';

    /**
     * Kept well below the backend's single PUT limit, as a failed single PUT has to be retried completely.
     */
    public const int MULTIPART_UPLOAD_THRESHOLD_IN_BYTES = 500 * 1024 * 1024;

    /**
     * Minimum part size, increased for large files to stay within the backend's maximum part count.
     */
    public const int MULTIPART_UPLOAD_PART_SIZE_IN_BYTES = 100 * 1024 * 1024;

    public function __construct(
        private S3Client $s3Client,
        private S3OperationFactory $s3OperationFactory,
        private S3ClientWrapper $s3ClientWrapper,
        private MimeTypeService $mimeTypeService,
        private S3TechnicalLimitsInterface $s3TechnicalLimits,
        private LoggerInterface $logger,
        S3TechnicalLimitsValidator $s3TechnicalLimitsValidator,
        private Stopwatch $stopwatch,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
        private int $multipartUploadThresholdInBytes = self::MULTIPART_UPLOAD_THRESHOLD_IN_BYTES,
        private int $multipartUploadPartSizeInBytes = self::MULTIPART_UPLOAD_PART_SIZE_IN_BYTES,
    ) {
        $s3TechnicalLimitsValidator->validate($this->multipartUploadThresholdInBytes, $this->multipartUploadPartSizeInBytes);
    }

    /**
     * @internal
     */
    public function createMultipartUploadFromMergeFileChunksOperation(MergeFileChunksOperationInterface $mergeFileChunksOperation): string
    {
        $createResult = $this->s3Client->createMultipartUpload([
            'Bucket' => $mergeFileChunksOperation->getStorageBucket(),
            'Key' => $mergeFileChunksOperation->getStorageKey(),
            'ContentType' => $this->getMimeTypeFromMergeFileChunksOperation($mergeFileChunksOperation),
        ]);

        $multipartUploadId = $createResult->getUploadId();

        if (null === $multipartUploadId) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to create multipart upload.');
        }

        return $multipartUploadId;
    }

    /**
     * @internal
     *
     * @return array<int, array{PartNumber: int, ETag: string}>
     */
    public function createUploadPartsFromMergeFileChunksOperation(MergeFileChunksOperationInterface $mergeFileChunksOperation, string $multipartUploadId): array
    {
        // `uploadPartCopy` is a server-side copy: AsyncAws results are lazy and only block on the first call to a
        // getter. All copies are issued here, before any of them is read, so the underlying HTTP client can run them
        // concurrently instead of waiting for each part to finish before starting the next.
        $copyResults = [];
        foreach ($mergeFileChunksOperation->getUploadKeys() as $i => $uploadKey) {
            $copyResults[$i] = $this->s3Client->uploadPartCopy([
                'Bucket' => $mergeFileChunksOperation->getStorageBucket(),
                'Key' => $mergeFileChunksOperation->getStorageKey(),
                'UploadId' => $multipartUploadId,
                'PartNumber' => $i + 1,
                'CopySource' => sprintf('%s/%s', $mergeFileChunksOperation->getUploadBucket(), $uploadKey),
            ]);
        }

        $parts = [];
        foreach ($copyResults as $i => $copyResult) {
            $copyPartResult = $copyResult->getCopyPartResult();
            if (null === $copyPartResult) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to read copy part result.');
            }

            $etag = $copyPartResult->getETag();
            if (null === $etag) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to read etag of copy part result.');
            }

            $parts[] = [
                'PartNumber' => $i + 1,
                'ETag' => $etag,
            ];
        }

        return $parts;
    }

    public function mergeFileChunks(MergeFileChunksOperationInterface $mergeFileChunksOperation): int
    {
        $multipartUploadId = $this->createMultipartUploadFromMergeFileChunksOperation($mergeFileChunksOperation);
        try {
            $this->stopwatch->start(self::PROFILER_MERGE_FILE_CHUNKS_CHUNK_MERGE);
            $parts = $this->createUploadPartsFromMergeFileChunksOperation($mergeFileChunksOperation, $multipartUploadId);
            $this->stopwatch->stop(self::PROFILER_MERGE_FILE_CHUNKS_CHUNK_MERGE);

            $this->stopwatch->start(self::PROFILER_MERGE_FILE_CHUNKS_TRANSFER);
            $this->s3Client->completeMultipartUpload([
                'Bucket' => $mergeFileChunksOperation->getStorageBucket(),
                'Key' => $mergeFileChunksOperation->getStorageKey(),
                'UploadId' => $multipartUploadId,
                'MultipartUpload' => [
                    'Parts' => $parts,
                ],
            ]);
            $this->stopwatch->stop(self::PROFILER_MERGE_FILE_CHUNKS_TRANSFER);
        } catch (Throwable $e) {
            $this->tryAbortMultipartUpload($mergeFileChunksOperation->getStorageBucket(), $mergeFileChunksOperation->getStorageKey(), $multipartUploadId);

            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Caught exception '%s' during multipart upload.", $e->getMessage()), previous: $e);
        }

        $mergedContentLength = $this->getContentLength(new FileOperation(
            $mergeFileChunksOperation->getStorageBucket(),
            $mergeFileChunksOperation->getStorageKey()
        ));

        // the previous object (different extension) is deleted by the caller once the element points to the new one

        return $mergedContentLength;
    }

    /**
     * Total size of all chunks which would be merged; null if a chunk is missing or unreadable.
     */
    public function getChunksContentLength(MergeFileChunksOperationInterface $mergeFileChunksOperation): ?int
    {
        $totalContentLength = 0;
        foreach ($mergeFileChunksOperation->getUploadKeys() as $uploadKey) {
            try {
                $totalContentLength += $this->getContentLength(new FileOperation(
                    $mergeFileChunksOperation->getUploadBucket(),
                    $uploadKey
                ));
            } catch (Throwable) {
                return null;
            }
        }

        return $totalContentLength;
    }

    public function deleteFileChunks(MergeFileChunksOperationInterface $mergeFileChunksOperation): void
    {
        $fileOperations = [];
        foreach ($mergeFileChunksOperation->getUploadKeys() as $uploadKey) {
            $fileOperations[] = new FileOperation($mergeFileChunksOperation->getUploadBucket(), $uploadKey);
        }

        $this->deleteFiles($fileOperations);
    }

    /**
     * Same steps as {@see deleteFile()} for each operation, but all S3 calls of a step are issued for every
     * operation before any of them is read, so the underlying HTTP client can run them concurrently instead of
     * resolving one file fully before starting the next.
     *
     * @param FileOperationInterface[] $fileOperations
     */
    private function deleteFiles(array $fileOperations): void
    {
        if ([] === $fileOperations) {
            return;
        }

        $objectConfigs = [];
        foreach ($fileOperations as $i => $fileOperation) {
            $objectConfigs[$i] = [
                'Bucket' => $fileOperation->getBucket(),
                'Key' => $fileOperation->getKey(),
            ];
        }

        $existsWaiters = [];
        foreach ($objectConfigs as $i => $objectConfig) {
            $existsWaiters[$i] = $this->s3Client->objectExists($objectConfig);
        }

        $objectConfigsToDelete = [];
        foreach ($existsWaiters as $i => $existsWaiter) {
            if ($this->s3ClientWrapper->isSuccessFromObjectExistsWaiter($existsWaiter)) {
                $objectConfigsToDelete[$i] = $objectConfigs[$i];
            }
        }

        if ([] === $objectConfigsToDelete) {
            return;
        }

        $deleteResults = [];
        foreach ($objectConfigsToDelete as $i => $objectConfig) {
            $deleteResults[$i] = $this->s3Client->deleteObject($objectConfig);
        }
        // every delete must actually be applied before the objects are checked again below, so all deletes (which run
        // concurrently among themselves) are resolved here, before any confirmation waiter is issued
        foreach ($deleteResults as $deleteResult) {
            $deleteResult->resolve();
        }

        $confirmationWaiters = [];
        foreach ($objectConfigsToDelete as $i => $objectConfig) {
            $confirmationWaiters[$i] = $this->s3Client->objectExists($objectConfig);
        }

        foreach ($confirmationWaiters as $confirmationWaiter) {
            if ($this->s3ClientWrapper->isSuccessFromObjectExistsWaiter($confirmationWaiter)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to delete file.');
            }
        }
    }

    /**
     * @return int length of the uploaded chunk
     */
    public function uploadFileChunk(UploadFileChunkOperationInterface $uploadFileChunkOperation): int
    {
        $this->s3Client->putObject([
            'Bucket' => $uploadFileChunkOperation->getUploadBucket(),
            'Key' => $uploadFileChunkOperation->getUploadKey(),
            'Body' => $uploadFileChunkOperation->getContent(),
            'ContentType' => $uploadFileChunkOperation->getMimeType(),
        ]);

        $uploadContentLength = $this->getContentLength(new FileOperation(
            $uploadFileChunkOperation->getUploadBucket(),
            $uploadFileChunkOperation->getUploadKey()
        ));

        $providedContentLength = $uploadFileChunkOperation->getContentLength();
        if (null !== $providedContentLength) {
            if ($providedContentLength !== $uploadContentLength) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('Inconsistent length values between provided content-length (%d) and actual content length (%d) detected.', $providedContentLength, $uploadContentLength));
            }
        }

        return $uploadContentLength;
    }

    public function uploadFile(UploadFileOperationInterface $uploadFileOperation): int
    {
        $contentLength = $uploadFileOperation->getContentLength();
        if (null !== $contentLength && $contentLength >= $this->multipartUploadThresholdInBytes) {
            return $this->uploadFileViaMultipartUpload($uploadFileOperation, $contentLength);
        }

        $uploadFileChunkOperation = $this->s3OperationFactory->createUploadFileChunkOperationFromUploadFileOperation($uploadFileOperation);
        $contentLength = $this->uploadFileChunk($uploadFileChunkOperation);

        $copyResult = $this->s3Client->copyObject([
            'Bucket' => $uploadFileOperation->getStorageBucket(),
            'Key' => $uploadFileOperation->getStorageKey(),
            'CopySource' => sprintf(
                '%s/%s',
                $uploadFileOperation->getUploadBucket(),
                $uploadFileOperation->getUploadKey()
            ),
            'ContentType' => $uploadFileOperation->getMimeType(),
            'MetadataDirective' => 'REPLACE',
        ]);

        $uploadChunkFileOperation = new FileOperation(
            $uploadFileOperation->getUploadBucket(),
            $uploadFileOperation->getUploadKey()
        );

        try {
            $this->s3ClientWrapper->resolveCopyObjectOutput($copyResult);
        } catch (Throwable $e) {
            // the copy failed, so clean up the now-unneeded upload-bucket chunk; failures here must only be logged,
            // never turned into the reported error
            $this->tryDeleteFile($uploadChunkFileOperation);

            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Upload failed: %s', $e->getMessage()), previous: $e);
        }

        // the copy already succeeded, i.e. the upload itself succeeded; a failure to clean up the now-redundant
        // upload-bucket chunk must not be reported as an upload failure
        // the previous object (different extension) is deleted by the caller once the element points to the new one
        $this->tryDeleteFile($uploadChunkFileOperation);

        return $contentLength;
    }

    /**
     * Failures are only logged, so that they do not replace the original exception/outcome.
     */
    private function tryDeleteFile(FileOperationInterface $fileOperation): void
    {
        try {
            $this->deleteFile($fileOperation);
        } catch (Throwable $e) {
            $this->logger->warning('Unable to delete upload-bucket chunk after uploadFile().', [
                'bucket' => $fileOperation->getBucket(),
                'key' => $fileOperation->getKey(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Skips the upload bucket, as `copyObject` has the same size limit as a single PUT. Only one part is held in
     * memory at a time.
     */
    private function uploadFileViaMultipartUpload(UploadFileOperationInterface $uploadFileOperation, int $contentLength): int
    {
        $storageBucket = $uploadFileOperation->getStorageBucket();
        $storageKey = $uploadFileOperation->getStorageKey();
        $partSizeInBytes = $this->getMultipartUploadPartSizeInBytes($contentLength);

        $multipartUploadId = $this->s3Client->createMultipartUpload([
            'Bucket' => $storageBucket,
            'Key' => $storageKey,
            'ContentType' => $uploadFileOperation->getMimeType(),
        ])->getUploadId();

        if (null === $multipartUploadId) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to create multipart upload.');
        }

        $uploadedContentLength = 0;
        try {
            $parts = [];
            $resource = $uploadFileOperation->getContent();
            // mime type detection and hashing have already consumed part of the stream
            \Safe\rewind($resource);
            while (!feof($resource)) {
                $body = \Safe\stream_get_contents($resource, $partSizeInBytes);
                if ('' === $body) {
                    break;
                }

                $partNumber = count($parts) + 1;
                $etag = $this->s3Client->uploadPart([
                    'Bucket' => $storageBucket,
                    'Key' => $storageKey,
                    'UploadId' => $multipartUploadId,
                    'PartNumber' => $partNumber,
                    'Body' => $body,
                ])->getETag();

                if (null === $etag) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Unable to read etag of uploaded part %d.', $partNumber));
                }

                $parts[] = [
                    'PartNumber' => $partNumber,
                    'ETag' => $etag,
                ];
                $uploadedContentLength += strlen($body);
            }

            // verified before completing, as a completed multipart upload would already replace the previous file
            if ($uploadedContentLength !== $contentLength) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('Inconsistent length values between provided content-length (%d) and actual content length (%d) detected.', $contentLength, $uploadedContentLength));
            }

            $this->s3Client->completeMultipartUpload([
                'Bucket' => $storageBucket,
                'Key' => $storageKey,
                'UploadId' => $multipartUploadId,
                'MultipartUpload' => [
                    'Parts' => $parts,
                ],
            ]);
        } catch (Throwable $e) {
            $this->tryAbortMultipartUpload($storageBucket, $storageKey, $multipartUploadId);

            if ($e instanceof Client400BadContentException) {
                throw $e;
            }

            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("Caught exception '%s' during multipart upload.", $e->getMessage()), previous: $e);
        }

        // the previous object (different extension) is deleted by the caller once the element points to the new one

        return $uploadedContentLength;
    }

    /**
     * Failures are only logged, so that they do not replace the original exception.
     */
    private function tryAbortMultipartUpload(string $bucket, string $key, string $multipartUploadId): void
    {
        try {
            // AsyncAws requests are lazy; resolve() forces a failure to be thrown here instead of on destruction
            $this->s3ClientWrapper->resolveAbortMultipartUploadOutput($this->s3Client->abortMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $key,
                'UploadId' => $multipartUploadId,
            ]));
        } catch (Throwable $e) {
            $this->logger->warning('Unable to abort multipart upload.', [
                'bucket' => $bucket,
                'key' => $key,
                'uploadId' => $multipartUploadId,
                'exception' => $e,
            ]);
        }
    }

    private function getMultipartUploadPartSizeInBytes(int $contentLength): int
    {
        $partSizeRequiredByMaxChunkCount = (int) ceil($contentLength / $this->s3TechnicalLimits->getMaxChunkCount());

        return max($this->multipartUploadPartSizeInBytes, $partSizeRequiredByMaxChunkCount);
    }

    /**
     * Server side copy of a stored object, the content type is kept. Objects which are too large for `copyObject` are
     * copied in parts.
     */
    public function copyFile(FileOperationInterface $source, FileOperationInterface $target): void
    {
        // keys contain the extension of the file, which may contain characters which are not valid in a URL
        $copySource = sprintf('%s/%s', $source->getBucket(), implode('/', array_map(rawurlencode(...), explode('/', $source->getKey()))));
        $contentLength = $this->getContentLength($source);
        if ($contentLength <= $this->s3TechnicalLimits->getMaxSinglePutSizeInBytes()) {
            $this->s3ClientWrapper->resolveCopyObjectOutput($this->s3Client->copyObject([
                'Bucket' => $target->getBucket(),
                'Key' => $target->getKey(),
                'CopySource' => $copySource,
            ]));

            return;
        }

        $multipartUploadId = $this->s3Client->createMultipartUpload([
            'Bucket' => $target->getBucket(),
            'Key' => $target->getKey(),
            'ContentType' => $this->getMimeTypeFromFile($source),
        ])->getUploadId();
        if (null === $multipartUploadId) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to create multipart upload.');
        }
        try {
            $partSize = $this->getMultipartUploadPartSizeInBytes($contentLength);
            $parts = [];
            for ($offset = 0; $offset < $contentLength; $offset += $partSize) {
                $partNumber = count($parts) + 1;
                $etag = $this->s3Client->uploadPartCopy([
                    'Bucket' => $target->getBucket(),
                    'Key' => $target->getKey(),
                    'CopySource' => $copySource,
                    'CopySourceRange' => sprintf('bytes=%d-%d', $offset, min($offset + $partSize, $contentLength) - 1),
                    'PartNumber' => $partNumber,
                    'UploadId' => $multipartUploadId,
                ])->getCopyPartResult()?->getETag();
                if (null === $etag) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to read etag of copy part result.');
                }
                $parts[] = ['PartNumber' => $partNumber, 'ETag' => $etag];
            }
            $this->s3Client->completeMultipartUpload([
                'Bucket' => $target->getBucket(),
                'Key' => $target->getKey(),
                'UploadId' => $multipartUploadId,
                'MultipartUpload' => ['Parts' => $parts],
            ])->resolve();
        } catch (Throwable $e) {
            $this->tryAbortMultipartUpload($target->getBucket(), $target->getKey(), $multipartUploadId);

            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Copying a file failed: %s', $e->getMessage()), previous: $e);
        }
    }

    /**
     * @return bool false if the object did not exist, i.e. there was nothing to delete
     */
    public function deleteFile(FileOperationInterface $fileOperation): bool
    {
        $objectConfig = [
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ];

        $objectExistsWaiter = $this->s3Client->objectExists($objectConfig);
        if (!$this->s3ClientWrapper->isSuccessFromObjectExistsWaiter($objectExistsWaiter)) {
            return false;
        }

        $this->s3Client->deleteObject($objectConfig);
        $objectExistsWaiter = $this->s3Client->objectExists($objectConfig);
        if ($this->s3ClientWrapper->isSuccessFromObjectExistsWaiter($objectExistsWaiter)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to delete file.');
        }

        return true;
    }

    public function existsFile(FileOperationInterface $fileOperation): bool
    {
        $objectConfig = [
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ];
        $objectExistsWaiter = $this->s3Client->objectExists($objectConfig);

        // asked once, a second call would send another request
        $state = $this->s3ClientWrapper->getStateFromObjectExistsWaiter($objectExistsWaiter);
        if (ObjectExistsWaiter::STATE_FAILURE === $state) {
            // e.g. an outage or wrong credentials; callers delete metadata of objects which do not exist
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf("The storage did not tell whether the object '%s' of the bucket '%s' exists.", $fileOperation->getKey(), $fileOperation->getBucket()));
        }

        return ObjectExistsWaiter::STATE_SUCCESS === $state;
    }

    public function getFile(FileOperationInterface $fileOperation): GetObjectOutput
    {
        $objectConfig = [
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ];

        return $this->s3Client->getObject($objectConfig);
    }

    /**
     * Reads the inclusive byte range [$start, $end].
     */
    public function getFileByteRange(FileOperationInterface $fileOperation, int $start, int $end): GetObjectOutput
    {
        return $this->s3Client->getObject([
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
            'Range' => sprintf('bytes=%d-%d', $start, $end),
        ]);
    }

    /**
     * @return resource
     */
    public function getFileAsResource(FileOperationInterface $fileOperation): mixed
    {
        $objectConfig = [
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ];

        $object = $this->s3Client->getObject($objectConfig);

        return $object->getBody()->getContentAsResource();
    }

    /**
     * @return resource
     */
    public function getFileRangeAsResource(FileOperationInterface $fileOperation, int $maxContentLength): mixed
    {
        if ($maxContentLength <= 0) {
            return \Safe\fopen('php://memory', 'r');
        }
        $contentLength = $this->getContentLength($fileOperation);
        $lengthToRead = min($contentLength, $maxContentLength);
        if ($lengthToRead <= 0) {
            // S3 rejects range requests against empty objects with a 416
            return \Safe\fopen('php://memory', 'r');
        }
        $result = $this->s3Client->getObject([
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
            'Range' => sprintf('bytes=0-%d', $lengthToRead - 1),
        ]);

        return $result->getBody()->getContentAsResource();
    }

    public function getContentLength(FileOperationInterface $fileOperation): int
    {
        $headResult = $this->s3Client->headObject([
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ]);
        $contentLength = $headResult->getContentLength();

        if (null === $contentLength) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to read content length of file.');
        }

        return $contentLength;
    }

    public function getEtag(FileOperationInterface $fileOperation): string
    {
        $headResult = $this->s3Client->headObject([
            'Bucket' => $fileOperation->getBucket(),
            'Key' => $fileOperation->getKey(),
        ]);

        $etag = $headResult->getETag();

        if (null === $etag) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to retrieve file.');
        }

        return $etag;
    }

    public function getMimeTypeFromFile(FileOperationInterface $fileOperation): string
    {
        $resource = $this->getFileRangeAsResource($fileOperation, MimeTypeService::NECESSARY_BYTES_FOR_MIME_TYPE_DETECTION);

        return $this->mimeTypeService->getMimeTypeFromResource($resource);
    }

    /**
     * Only the first chunk is used for detection, which is sufficient due to the minimum chunk size of 5 MiB.
     */
    public function getMimeTypeFromMergeFileChunksOperation(MergeFileChunksOperationInterface $mergeFileChunksOperation): string
    {
        $uploadKeys = $mergeFileChunksOperation->getUploadKeys();
        if (0 === count($uploadKeys)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Creating a single file from multiple uploaded chunks requires at least one chunk to be present, got none.');
        }

        return $this->getMimeTypeFromFile(new FileOperation(
            $mergeFileChunksOperation->getUploadBucket(),
            $uploadKeys[0]
        ));
    }
}
