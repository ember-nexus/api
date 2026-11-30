<?php

declare(strict_types=1);

namespace App\Type;

use App\Contract\UploadInterface;
use DateTime;

final readonly class Upload implements UploadInterface
{
    /**
     * @param list<string> $chunkIds
     */
    public function __construct(
        private Uuid $id,
        private ?int $uploadLength,
        private int $uploadOffset,
        private bool $uploadComplete,
        private Uuid $uploadTarget,
        private array $chunkIds,
        private Uuid $uploadOwner,
        private string $extension,
        private DateTime $expires,
        private ?string $hashState = null,
        private bool $targetHadFileAtCreation = false,
        private ?UploadFinalizationState $finalizationState = null,
        private ?string $finalizationError = null,
    ) {
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUploadLength(): ?int
    {
        return $this->uploadLength;
    }

    public function getUploadOffset(): int
    {
        return $this->uploadOffset;
    }

    public function isUploadComplete(): bool
    {
        return $this->uploadComplete;
    }

    public function getUploadTarget(): Uuid
    {
        return $this->uploadTarget;
    }

    public function getAlreadyUploadedChunks(): int
    {
        return count($this->chunkIds);
    }

    /**
     * @return list<string>
     */
    public function getChunkIds(): array
    {
        return $this->chunkIds;
    }

    public function getLastChunkId(): ?string
    {
        return [] === $this->chunkIds ? null : $this->chunkIds[array_key_last($this->chunkIds)];
    }

    public function getUploadOwner(): Uuid
    {
        return $this->uploadOwner;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function getExpires(): DateTime
    {
        return $this->expires;
    }

    public function getHashState(): ?string
    {
        return $this->hashState;
    }

    /**
     * Whether the target already had a file when this upload was created (a resumable replace started through
     * `PUT`); such an upload is expected to still have `hasFile === true` right up to completion, so file-conflict
     * checks elsewhere only apply when this is false.
     */
    public function targetHadFileAtCreation(): bool
    {
        return $this->targetHadFileAtCreation;
    }

    public function getFinalizationState(): ?UploadFinalizationState
    {
        return $this->finalizationState;
    }

    public function getFinalizationError(): ?string
    {
        return $this->finalizationError;
    }
}
