<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\Request\ResumableUploadRequestFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\StreamHelper;
use App\Security\AuthProvider;
use App\Service\DigestService;
use App\Service\ElementManager;
use App\Service\EtagService;
use App\Service\FileSizeLimitService;
use App\Service\IncrementalHashService;
use App\Service\MimeTypeService;
use App\Service\S3Service;
use App\Service\Worker\WorkerJobService;
use App\Type\FileHashAlgorithm;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Safe\fclose;

/**
 * `PUT /<id>/rendition/<name>`: the same contract as the direct upload of files (Content-Disposition for the extension,
 * mime type detected from the content, `Repr-Digest` / `Content-Digest` verification), but renditions are small, so
 * resumable uploads are not supported.
 *
 * Order: object first, then the metadata, then the object of a previous extension. A failing metadata write leaves the
 * new object behind (orphaned or with overwritten bytes), `rendition:check` finds those.
 */
class RenditionUploadService
{
    public function __construct(
        private ResumableUploadRequestFactory $resumableUploadRequestFactory,
        private RenditionDefinitionService $renditionDefinitionService,
        private RenditionService $renditionService,
        private ElementManager $elementManager,
        private S3Service $s3Service,
        private S3OperationFactory $s3OperationFactory,
        private IncrementalHashService $incrementalHashService,
        private DigestService $digestService,
        private MimeTypeService $mimeTypeService,
        private FileSizeLimitService $fileSizeLimitService,
        private AuthProvider $authProvider,
        private WorkerJobService $workerJobService,
        private EtagService $etagService,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    public function write(Uuid $elementId, string $name, Request $request): Response
    {
        $definition = $this->renditionDefinitionService->getOrFail($name);
        $element = $this->elementManager->getElementOrFail($elementId);
        if (!$this->hasFile($element)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $jobSourceHash = $this->getCurrentJobSourceHash($element);

        $maxSize = min($definition->maxSize, RenditionDefinitionService::HARD_MAX_SIZE, $this->fileSizeLimitService->getMaxFileSizeInBytes());
        $uploadRequest = $this->resumableUploadRequestFactory->createResumableUploadRequestFromRequest($request, $elementId);
        if (false === $uploadRequest->isUploadComplete()) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Renditions can not be uploaded in chunks, send the whole content in one request.');
        }
        $contentLength = $uploadRequest->getContentLength();
        if (null !== $contentLength) {
            $this->assertWithinLimit($name, $contentLength, $maxSize);
        }

        $resource = $uploadRequest->getContent();
        $size = StreamHelper::getSize($resource);
        $this->assertWithinLimit($name, $size, $maxSize);
        $hash = $this->hash($resource);
        foreach (['Repr-Digest', 'Content-Digest'] as $headerName) {
            $headerValue = $request->headers->get($headerName);
            if (null !== $headerValue) {
                $this->digestService->assertDigestMatches($headerName, $headerValue, $hash);
            }
        }

        $mimeType = $this->mimeTypeService->getMimeTypeFromResource($resource);
        \Safe\rewind($resource);
        $extension = $uploadRequest->getExtension();
        $uploadFileOperation = $this->s3OperationFactory->createRenditionUploadFileOperation($elementId, $name, $extension, $resource, $size, $mimeType);
        $uploadedSize = $this->s3Service->uploadFile($uploadFileOperation);
        // the S3 client may already have closed the resource while uploading it
        /** @psalm-suppress RedundantConditionGivenDocblockType */
        if (is_resource($resource)) {
            fclose($resource);
        }

        $userId = $this->authProvider->getUserId();
        try {
            $result = $this->renditionService->writeMetadata($elementId, $name, [
                'mimeType' => $mimeType,
                'extension' => $extension,
                'size' => $uploadedSize,
                'hash' => 'sha256:'.$hash,
            ], $userId, $jobSourceHash);
        } catch (Client404NotFoundException $exception) {
            // the element was deleted while its rendition was uploaded
            $this->renditionService->deleteObjectByExtension($elementId, $name, $extension);

            throw $exception;
        }

        if (null !== $result['previousExtension'] && $result['previousExtension'] !== $extension) {
            $this->renditionService->deleteObjectByExtension($elementId, $name, $result['previousExtension']);
        }

        $this->logger->info('Rendition written.', [
            'elementId' => $elementId->toString(),
            'rendition' => $name,
            'userId' => $userId->toString(),
            'jobId' => $this->authProvider->getJobScope()?->jobId,
            'size' => $uploadedSize,
        ]);

        $response = $result['created'] ? new CreatedResponse() : new NoContentResponse();
        $response->headers->set('ETag', sprintf('"sha256:%s"', $hash));
        // otherwise the ETag of the request, the one of the replaced rendition, is set on the response
        $this->etagService->refreshCurrentRequestEtag();

        return $response;
    }

    private function hasFile(NodeElementInterface|RelationElementInterface $element): bool
    {
        return $element->hasProperty('hasFile') && true === $element->getProperty('hasFile');
    }

    /**
     * @param resource $resource
     */
    private function hash(mixed $resource): string
    {
        $context = $this->incrementalHashService->createContext(FileHashAlgorithm::SHA_256->value);
        $this->incrementalHashService->updateFromResource($context, $resource);

        return $this->incrementalHashService->finalize($context);
    }

    private function assertWithinLimit(string $name, int $size, int $maxSize): void
    {
        if ($size > $maxSize) {
            // the file endpoints answer 400 for too large content, so do the renditions
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The rendition '%s' has to be at most %d bytes long, got %d.", $name, $maxSize, $size));
        }
    }

    /**
     * The hash of the file which the job of this request got, `null` if no job writes. Outdated writes are rejected
     * before the upload, which would overwrite the object of a newer rendition.
     */
    private function getCurrentJobSourceHash(NodeElementInterface|RelationElementInterface $element): ?string
    {
        $jobId = $this->authProvider->getJobScope()?->jobId;
        $sourceHash = null === $jobId ? null : $this->workerJobService->getSourceHash($jobId);
        if (null !== $sourceHash && $sourceHash !== ($this->renditionService->getSourceHash($element) ?? '')) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('The file of the element was replaced after the job was started, its renditions are outdated.');
        }

        return $sourceHash;
    }
}
