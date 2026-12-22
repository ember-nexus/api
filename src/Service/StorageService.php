<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Type\DashJoinedKey;
use App\Type\DottedName;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;

class StorageService
{
    public const string UPLOAD_EXTENSION = 'wip';

    public function __construct(
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Appends the extension to a path or key; an empty extension means that the file has no extension at all, so no
     * trailing dot is added.
     */
    public function appendExtension(string $pathWithoutExtension, string $extension): string
    {
        return (string) new DottedName($pathWithoutExtension, $extension);
    }

    public function getStorageBucketKey(Uuid $id, string $extension): string
    {
        return $this->appendExtension(
            $this->uuidToNestedFolderStructure(
                $id,
                $this->emberNexusConfiguration->getFileS3StorageBucketLevels(),
                $this->emberNexusConfiguration->getFileS3StorageBucketLevelLength(),
            ),
            $extension
        );
    }

    /**
     * Key of a rendition: the folder structure of the storage bucket, then the folder of the element, then the rendition.
     * The extension falls back to `bin`.
     */
    public function getRenditionBucketKey(Uuid $id, string $renditionName, string $extension): string
    {
        return sprintf(
            '%s/%s',
            $this->uuidToNestedFolderStructure(
                $id,
                $this->emberNexusConfiguration->getFileS3StorageBucketLevels(),
                $this->emberNexusConfiguration->getFileS3StorageBucketLevelLength(),
            ),
            $this->appendExtension($renditionName, '' === $extension ? 'bin' : $extension)
        );
    }

    /**
     * Prefix shared by all renditions of an element, ends with a slash.
     */
    public function getRenditionBucketPrefix(Uuid $id): string
    {
        return $this->uuidToNestedFolderStructure(
            $id,
            $this->emberNexusConfiguration->getFileS3StorageBucketLevels(),
            $this->emberNexusConfiguration->getFileS3StorageBucketLevelLength(),
        ).'/';
    }

    /**
     * @param string|null $chunkId null for uploads which consist of a single object and have no chunk attempts
     */
    public function getUploadBucketKey(Uuid $id, int $chunkIndex, ?string $chunkId = null): string
    {
        if (null !== $chunkId && 1 !== \Safe\preg_match('/^[0-9A-Za-z]{1,64}$/', $chunkId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Chunk id has to be an alphanumeric string with at most 64 characters.');
        }
        $digits = $this->emberNexusConfiguration->getFileUploadChunkDigitsLength();
        if ($chunkIndex < 0) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Chunk index can not be less than 0.');
        }
        $maxIndex = (int) (10 ** $digits) - 1;
        if ($chunkIndex > $maxIndex) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Chunk index can not be longer than %d digits, i.e. bigger than %d.', $digits, $maxIndex));
        }

        return (string) new DottedName(
            (string) new DashJoinedKey(
                $this->uuidToNestedFolderStructure(
                    $id,
                    $this->emberNexusConfiguration->getFileS3UploadBucketLevels(),
                    $this->emberNexusConfiguration->getFileS3UploadBucketLevelLength(),
                ),
                str_pad((string) $chunkIndex, $digits, '0', STR_PAD_LEFT),
                $chunkId,
            ),
            self::UPLOAD_EXTENSION
        );
    }

    public function uuidToNestedFolderStructure(Uuid $uuid, int $levels = 0, int $levelLength = 2): string
    {
        // the leading part of a uuid is a timestamp, so the random tail is used for sharding
        $uuidAsHexString = $uuid->getRandomHex();
        if ($levels < 0) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to generate nested folder structure from uuid with negative level argument.', ['levels' => $levels]);
        }
        if ($levelLength < 1) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to generate nested folder structure from uuid with level length less than 1.', ['levelLength' => $levelLength]);
        }
        if ($levels * $levelLength >= strlen($uuidAsHexString)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Unable to generate nested folder structure as long as product of levels and level length exceeds length of the random part of the uuid.', ['levels' => $levels, 'levelLength' => $levelLength, 'product' => $levels * $levelLength, 'limit' => strlen($uuidAsHexString) - 1]);
        }

        $parts = [];
        for ($i = 0; $i < $levels; ++$i) {
            $parts[] = substr($uuidAsHexString, $levelLength * $i, $levelLength);
        }

        return sprintf(
            '%s%s%s',
            implode('/', $parts),
            $levels > 0 ? '/' : '',
            $uuid->toString()
        );
    }
}
