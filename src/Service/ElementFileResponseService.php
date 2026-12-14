<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Type\Response\BinaryStreamResponse;
use ArrayAccess;
use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The binary of an element as response, including `Range` requests; used by every endpoint which downloads files.
 * Access has to be checked by the caller.
 */
class ElementFileResponseService
{
    public function __construct(
        private ElementService $elementService,
        private FileNameService $fileNameService,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private FileRangeService $fileRangeService,
        private DigestService $digestService,
        private EtagService $etagService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    public function createResponse(NodeElementInterface|RelationElementInterface $element, Request $request, ?string $fileName = null): BinaryStreamResponse
    {
        if (!$this->elementService->hasFile($element)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $fileName ??= $this->elementService->getFileName($element);
        $fileNameFallback = $this->fileNameService->getAsciiSafeFileName($fileName);

        $fileOperation = $this->s3OperationFactory->createFileOperationFromElement($element);

        $doesFileExist = $this->s3Service->existsFile($fileOperation);
        if (false === $doesFileExist) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $reprDigestHeaderValue = $this->getReprDigestHeaderValue($element);
        $contentType = $this->getStoredContentType($element);

        $rangeHeader = $request->headers->get('Range');
        // a failed `If-Range` precondition ignores the `Range` header and answers the full file
        if (null !== $rangeHeader && $this->fileRangeService->isRangeConditionSatisfied(
            $request->headers->get('If-Range'),
            $this->etagService->getCurrentRequestEtag()?->getEtag()
        )) {
            $totalContentLength = $this->s3Service->getContentLength($fileOperation);
            $range = $this->fileRangeService->parseRangeHeader($rangeHeader, $totalContentLength);
            $object = $this->s3Service->getFileByteRange($fileOperation, $range->getStart(), $range->getEnd());

            return $this->withLastModified(new BinaryStreamResponse($object, $fileName, $fileNameFallback, $range, $reprDigestHeaderValue, $contentType), $element);
        }

        $object = $this->s3Service->getFile($fileOperation);

        return $this->withLastModified(new BinaryStreamResponse($object, $fileName, $fileNameFallback, reprDigestHeaderValue: $reprDigestHeaderValue, contentType: $contentType), $element);
    }

    private function withLastModified(BinaryStreamResponse $response, NodeElementInterface|RelationElementInterface $element): BinaryStreamResponse
    {
        /** @psalm-suppress MixedAssignment */
        $updatedAt = $element->hasProperty('updatedAt') ? $element->getProperty('updatedAt') : null;
        if ($updatedAt instanceof DateTimeInterface) {
            $response->setLastModified(DateTimeImmutable::createFromInterface($updatedAt));
            // Symfony would derive another value from `Last-Modified`
            $response->headers->set('Cache-Control', 'no-cache, private');
        }

        return $response;
    }

    private function getStoredContentType(NodeElementInterface|RelationElementInterface $element): ?string
    {
        if (!$element->hasProperty('file')) {
            return null;
        }
        $fileProperty = $element->getProperty('file');
        if (!is_array($fileProperty) && !($fileProperty instanceof ArrayAccess)) {
            return null;
        }
        $mimeType = $fileProperty['mimeType'] ?? null;
        if (!is_string($mimeType) || '' === $mimeType) {
            return null;
        }

        return $mimeType;
    }

    private function getReprDigestHeaderValue(NodeElementInterface|RelationElementInterface $element): ?string
    {
        if (!$element->hasProperty('file')) {
            return null;
        }
        $fileProperty = $element->getProperty('file');
        // nested values from MongoDB may still be BSONDocument instances instead of plain arrays
        if (!is_array($fileProperty) && !($fileProperty instanceof ArrayAccess)) {
            return null;
        }
        $hash = $fileProperty['hash'] ?? null;
        if (!is_array($hash) && !($hash instanceof ArrayAccess)) {
            return null;
        }
        $sha256 = $hash['sha256'] ?? null;
        if (!is_string($sha256) || 64 !== strlen($sha256)) {
            return null;
        }

        return $this->digestService->formatDigestHeaderValue($sha256);
    }
}
