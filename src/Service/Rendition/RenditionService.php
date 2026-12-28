<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\S3\FileOperationInterface;
use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Helper\JsonObjectHelper;
use App\Service\ElementManager;
use App\Service\S3Service;
use App\Type\RedisPrefixType;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads and writes the metadata of renditions, the property `_renditions` of an element, and deletes their objects.
 *
 * Only this property is written, see {@see RenditionMetadataStore}: no lifecycle events, `updatedAt` and the ETag of
 * the element stay as they are. The read-modify-write of the property is serialized per element with a
 * short lock, so that two renditions which are written at the same time (a worker writes all of its renditions in
 * parallel) do not overwrite each other.
 */
class RenditionService
{
    public const string PROPERTY = '_renditions';
    public const int LOCK_TTL_IN_MILLISECONDS = 10000;
    public const int LOCK_WAIT_IN_MILLISECONDS = 8000;

    public function __construct(
        private ElementManager $elementManager,
        private RenditionMetadataStore $renditionMetadataStore,
        private RedisClient $redisClient,
        private S3OperationFactory $s3OperationFactory,
        private S3Service $s3Service,
        private LoggerInterface $logger,
        private Server500InternalServerErrorExceptionFactory $server500InternalServerErrorExceptionFactory,
    ) {
    }

    /**
     * The metadata of all renditions of the element, by rendition name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getMetadata(NodeElementInterface|RelationElementInterface $element): array
    {
        if (!$element->hasProperty(self::PROPERTY)) {
            return [];
        }
        /** @psalm-suppress MixedAssignment */
        $raw = JsonObjectHelper::fromDatabase($element->getProperty(self::PROPERTY));
        if (!is_array($raw)) {
            return [];
        }
        $metadata = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($raw as $name => $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $metadata[(string) $name] = $entry;
            }
        }
        ksort($metadata, SORT_STRING);

        return $metadata;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRenditionMetadata(NodeElementInterface|RelationElementInterface $element, string $name): ?array
    {
        return $this->getMetadata($element)[$name] ?? null;
    }

    /**
     * Hash of the file of the element in the notation of renditions, `sha256:<hex>`; null if the element has no file or
     * the file has no hash.
     */
    public function getSourceHash(NodeElementInterface|RelationElementInterface $element): ?string
    {
        if (!$element->hasProperty('hasFile') || true !== $element->getProperty('hasFile') || !$element->hasProperty('file')) {
            return null;
        }
        /** @psalm-suppress MixedAssignment */
        $file = JsonObjectHelper::fromDatabase($element->getProperty('file'));
        if (!is_array($file) || !is_array($file['hash'] ?? null)) {
            return null;
        }
        /** @psalm-suppress MixedAssignment */
        $sha256 = $file['hash']['sha256'] ?? null;

        return is_string($sha256) && '' !== $sha256 ? 'sha256:'.strtolower($sha256) : null;
    }

    /**
     * A rendition is stale if it was made from another file than the current one. Without a current hash nothing can
     * be compared, the rendition is stale then as well.
     *
     * @param array<string, mixed> $metadata
     */
    public function isStale(array $metadata, ?string $currentSourceHash): bool
    {
        /** @psalm-suppress MixedAssignment */
        $sourceHash = $metadata['sourceHash'] ?? null;

        return null === $currentSourceHash || !is_string($sourceHash) || $sourceHash !== $currentSourceHash;
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function toResponseArray(string $name, array $metadata, ?string $currentSourceHash): array
    {
        return [
            'type' => '_Rendition',
            'name' => $name,
            'mimeType' => $metadata['mimeType'] ?? null,
            'extension' => $metadata['extension'] ?? null,
            // the same names and shape as the `file` property of elements
            'contentLength' => $metadata['size'] ?? null,
            'hash' => is_string($metadata['hash'] ?? null) ? ['sha256' => str_replace('sha256:', '', $metadata['hash'])] : null,
            'stale' => $this->isStale($metadata, $currentSourceHash),
            'createdAt' => $metadata['createdAt'] ?? null,
            'updatedAt' => $metadata['updatedAt'] ?? null,
            'createdBy' => $metadata['createdBy'] ?? null,
            'updatedBy' => $metadata['updatedBy'] ?? null,
        ];
    }

    /**
     * Whether both entries describe the same object; a rendition can be written again between reading and removing it.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $read
     */
    public static function isSameObject(array $current, array $read): bool
    {
        return ($current['hash'] ?? null) === ($read['hash'] ?? null) && ($current['extension'] ?? null) === ($read['extension'] ?? null);
    }

    public function createFileOperation(Uuid $elementId, string $name, string $extension): FileOperationInterface
    {
        return $this->s3OperationFactory->createRenditionFileOperation($elementId, $name, $extension);
    }

    /**
     * The objects of all renditions of the element, e.g. to delete them together with the element.
     *
     * @return list<FileOperationInterface>
     */
    public function getFileOperations(NodeElementInterface|RelationElementInterface $element): array
    {
        $elementId = $element->getId();
        if (null === $elementId) {
            return [];
        }
        $operations = [];
        foreach ($this->getMetadata($element) as $name => $metadata) {
            /** @psalm-suppress MixedAssignment */
            $extension = $metadata['extension'] ?? '';
            $operations[] = $this->createFileOperation($elementId, $name, is_string($extension) ? $extension : '');
        }

        return $operations;
    }

    /**
     * Stores the metadata of a written rendition. The first write sets `createdAt` and `createdBy`.
     *
     * @param array{mimeType: string, extension: string, size: int, hash: string} $rendition
     * @param string|null                                                         $jobSourceHash hash of the file when the job which writes was handed out, empty if the element
     *                                                                                           had none; null without a job, the current file is the source then
     *
     * @return array{created: bool, previousExtension: string|null}
     */
    public function writeMetadata(Uuid $elementId, string $name, array $rendition, Uuid $userId, ?string $jobSourceHash = null): array
    {
        return $this->withLock($elementId, function () use ($elementId, $name, $rendition, $userId, $jobSourceHash): array {
            $element = $this->elementManager->getElementOrFail($elementId);
            $metadata = $this->getMetadata($element);
            $previous = $metadata[$name] ?? null;
            $now = gmdate(DATE_ATOM);
            $entry = [
                'mimeType' => $rendition['mimeType'],
                'extension' => $rendition['extension'],
                'size' => $rendition['size'],
                'hash' => $rendition['hash'],
                // a file which was replaced since makes the rendition stale
                'sourceHash' => null === $jobSourceHash ? $this->getSourceHash($element) : ('' === $jobSourceHash ? null : $jobSourceHash),
                'createdAt' => is_string($previous['createdAt'] ?? null) ? $previous['createdAt'] : $now,
                'updatedAt' => $now,
                'createdBy' => is_string($previous['createdBy'] ?? null) ? $previous['createdBy'] : $userId->toString(),
                'updatedBy' => $userId->toString(),
            ];
            $metadata[$name] = $entry;
            $this->renditionMetadataStore->write($element, $metadata);

            $previousExtension = null !== $previous && is_string($previous['extension'] ?? null) ? $previous['extension'] : null;

            return ['created' => null === $previous, 'previousExtension' => $previousExtension];
        });
    }

    /**
     * Removes the metadata of the renditions for which the filter returns true and returns what was removed, by name.
     *
     * @param callable(string, array<string, mixed>, string|null): bool $filter name, metadata and the current source hash
     *
     * @return array<string, array<string, mixed>>
     */
    public function removeMetadata(Uuid $elementId, callable $filter): array
    {
        return $this->withLock($elementId, function () use ($elementId, $filter): array {
            $element = $this->elementManager->getElementOrFail($elementId);
            $metadata = $this->getMetadata($element);
            $sourceHash = $this->getSourceHash($element);
            $removed = [];
            foreach ($metadata as $name => $entry) {
                if ($filter($name, $entry, $sourceHash)) {
                    $removed[$name] = $entry;
                    unset($metadata[$name]);
                }
            }
            if ([] !== $removed) {
                $this->renditionMetadataStore->write($element, $metadata);
            }

            return $removed;
        });
    }

    /**
     * Deletes the renditions for which the filter returns true: the metadata first, then the objects. A failing object
     * delete only leaves an orphaned object behind, which `rendition:check` finds.
     *
     * @param callable(string, array<string, mixed>, string|null): bool $filter
     *
     * @return list<string> the names of the deleted renditions
     */
    public function deleteRenditions(Uuid $elementId, callable $filter): array
    {
        $removed = $this->removeMetadata($elementId, $filter);
        foreach ($removed as $name => $entry) {
            $this->deleteObject($elementId, $name, $entry);
        }

        return array_keys($removed);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function deleteObject(Uuid $elementId, string $name, array $metadata): void
    {
        /** @psalm-suppress MixedAssignment */
        $extension = $metadata['extension'] ?? '';
        try {
            $this->s3Service->deleteFile($this->createFileOperation($elementId, $name, is_string($extension) ? $extension : ''));
        } catch (Throwable $throwable) {
            $this->logger->warning('Unable to delete the object of a rendition, it is orphaned now.', ['elementId' => $elementId->toString(), 'rendition' => $name, 'exception' => $throwable]);
        }
    }

    public function deleteObjectByExtension(Uuid $elementId, string $name, string $extension): void
    {
        $this->deleteObject($elementId, $name, ['extension' => $extension]);
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withLock(Uuid $elementId, callable $callback): mixed
    {
        $key = RedisPrefixType::LOCK_RENDITION->value.$elementId->toString();
        $token = Uuid::generate()->toString();
        $deadline = microtime(true) + ((float) self::LOCK_WAIT_IN_MILLISECONDS / 1000.0);
        while (null === $this->redisClient->set($key, $token, 'PX', self::LOCK_TTL_IN_MILLISECONDS, 'NX')) {
            if (microtime(true) > $deadline) {
                throw $this->server500InternalServerErrorExceptionFactory->createFromTemplate('Unable to lock the renditions of the element, another request is writing them.', ['elementId' => $elementId->toString()]);
            }
            usleep(50000);
        }
        try {
            return $callback();
        } finally {
            if ($this->redisClient->get($key) === $token) {
                $this->redisClient->del($key);
            }
        }
    }
}
