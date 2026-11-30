<?php

declare(strict_types=1);

namespace App\Factory\Type;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\UploadInterface;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\PropertyParseService;
use App\Type\Upload;
use App\Type\UploadFinalizationState;
use DateTime;

class UploadFactory
{
    public function __construct(
        private PropertyParseService $propertyParseService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    public function createUploadFromElement(NodeElementInterface|RelationElementInterface $element): UploadInterface
    {
        if (!($element instanceof NodeElementInterface)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Upload element must be a node, not a relation.');
        }

        $label = $element->getLabel();
        if ('Upload' !== $label) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('Can not cast element of type %s to upload.', $label ?? '<null>'));
        }
        $id = $element->getId();
        if (null === $id) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Upload expects element id to not be null.');
        }

        $properties = $element->getProperties();

        return new Upload(
            $id,
            $this->propertyParseService->getUploadLengthFromProperties($properties),
            $this->propertyParseService->getUploadOffsetFromProperties($properties),
            $this->propertyParseService->isUploadCompleteFromProperties($properties),
            $this->propertyParseService->getUploadTargetFromProperties($properties),
            $this->propertyParseService->getChunkIdsFromProperties($properties),
            $this->propertyParseService->getUploadOwnerFromProperties($properties),
            $this->propertyParseService->getExtensionFromProperties($properties),
            $this->propertyParseService->getExpiresFromProperties($properties),
            $this->propertyParseService->getHashStateFromProperties($properties),
            $this->propertyParseService->targetHadFileAtCreationFromProperties($properties),
            $this->propertyParseService->getFinalizationStateFromProperties($properties),
            $this->propertyParseService->getFinalizationErrorFromProperties($properties)
        );
    }

    public function markUploadAsComplete(UploadInterface $upload): UploadInterface
    {
        return new Upload(
            $upload->getId(),
            $upload->getUploadLength(),
            $upload->getUploadOffset(),
            true,
            $upload->getUploadTarget(),
            $upload->getChunkIds(),
            $upload->getUploadOwner(),
            $upload->getExtension(),
            $upload->getExpires(),
            $upload->getHashState(),
            $upload->targetHadFileAtCreation()
        );
    }

    public function addNewChunkToUpload(UploadInterface $upload, int $chunkLength, string $chunkId, ?string $hashState = null): UploadInterface
    {
        return new Upload(
            $upload->getId(),
            $upload->getUploadLength(),
            $upload->getUploadOffset() + $chunkLength,
            $upload->isUploadComplete(),
            $upload->getUploadTarget(),
            [...$upload->getChunkIds(), $chunkId],
            $upload->getUploadOwner(),
            $upload->getExtension(),
            $upload->getExpires(),
            $hashState ?? $upload->getHashState(),
            $upload->targetHadFileAtCreation()
        );
    }

    /**
     * The chunks are gone once the file exists, only the record is kept until $expires to answer status requests.
     */
    public function markUploadAsFinalized(UploadInterface $upload, DateTime $expires): UploadInterface
    {
        return $this->createTerminalUpload($upload, $expires, UploadFinalizationState::COMPLETED, null);
    }

    public function markUploadAsFailed(UploadInterface $upload, DateTime $expires, string $error): UploadInterface
    {
        return $this->createTerminalUpload($upload, $expires, UploadFinalizationState::FAILED, $error);
    }

    private function createTerminalUpload(UploadInterface $upload, DateTime $expires, UploadFinalizationState $state, ?string $error): UploadInterface
    {
        return new Upload(
            $upload->getId(),
            $upload->getUploadLength(),
            $upload->getUploadOffset(),
            true,
            $upload->getUploadTarget(),
            [],
            $upload->getUploadOwner(),
            $upload->getExtension(),
            $expires,
            null,
            $upload->targetHadFileAtCreation(),
            $state,
            $error
        );
    }

    public function markUploadAsFinalizing(UploadInterface $upload, ?string $hashState = null): UploadInterface
    {
        return new Upload(
            $upload->getId(),
            $upload->getUploadLength(),
            $upload->getUploadOffset(),
            true,
            $upload->getUploadTarget(),
            $upload->getChunkIds(),
            $upload->getUploadOwner(),
            $upload->getExtension(),
            $upload->getExpires(),
            $hashState ?? $upload->getHashState(),
            $upload->targetHadFileAtCreation(),
            UploadFinalizationState::FINALIZING
        );
    }
}
