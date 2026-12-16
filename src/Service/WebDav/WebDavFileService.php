<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\ElementFileDeletionService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileNameService;
use App\Service\S3Service;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\StorageService;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use Closure;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Files of elements which `MOVE` and `COPY` take over from other elements.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class WebDavFileService
{
    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private ElementFileDeletionService $elementFileDeletionService,
        private S3Service $s3Service,
        private StorageService $storageService,
        private FileNameService $fileNameService,
        private SchemaFileRuleService $schemaFileRuleService,
        private EventDispatcherInterface $eventDispatcher,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Replaces the file of the target with a copy of the file of the source, like a `PUT` of its content would.
     *
     * @param string  $targetSegment path segment of the target, which decides the extension
     * @param Closure $beforeWrite   called once nothing can refuse the replacement anymore
     */
    public function replaceBinary(Uuid $sourceId, Uuid $targetId, string $targetSegment, Closure $beforeWrite): void
    {
        $source = $this->elementManager->getElementOrFail($sourceId);
        $target = $this->elementManager->getElementOrFail($targetId);
        $file = $source->getProperty('file');
        if (!is_array($file)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected the element to have a file.');
        }
        $extension = $this->fileNameService->getExtensionFromFileName($targetSegment);
        if ('' === $extension) {
            $extension = $this->elementService->getFileNameExtension($this->elementService->hasFile($target) ? $target : $source);
        }
        $file['extension'] = $extension;

        $this->schemaFileRuleService->assertFilesEnabled($target);
        $this->assertFileAllowed($target, $file);

        $sourceFile = $this->getFileOperation($source);
        $previousFile = $this->elementService->hasFile($target) ? $this->getFileOperation($target) : null;
        $newFile = $this->createFileOperation($targetId, $extension);

        $beforeWrite();
        $this->s3Service->copyFile($sourceFile, $newFile);

        $target->addProperty('file', $file);
        $target->addProperty('hasFile', true);
        $this->elementManager->merge($target);
        $this->elementManager->flush();
        if (null !== $previousFile && $previousFile->getKey() !== $newFile->getKey()) {
            $this->elementFileDeletionService->deleteFile($previousFile, $targetId);
        }
        $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($targetId));
    }

    /**
     * @param array<array-key, mixed> $file
     */
    public function assertFileAllowed(NodeElementInterface|RelationElementInterface $element, array $file): void
    {
        /** @var array{contentLength?: int, mimeType?: string, extension?: string, hash?: array{sha256?: string}} $file */
        $size = $file['contentLength'] ?? 0;
        $mimeType = $file['mimeType'] ?? 'application/octet-stream';
        $extension = $file['extension'] ?? '';
        $hash = $file['hash']['sha256'] ?? '';
        $this->schemaFileRuleService->assertSizeAllowed($element, $size);
        $this->schemaFileRuleService->assertMimeTypeAllowed($element, $mimeType);
        $this->schemaFileRuleService->assertRulesAllowFile($element, $size, $mimeType, $extension, $hash);
    }

    public function getFileOperation(NodeElementInterface|RelationElementInterface $element): FileOperation
    {
        return $this->createFileOperation($this->elementService->getElementId($element), $this->elementService->getFileNameExtension($element));
    }

    public function createFileOperation(Uuid $elementId, string $extension): FileOperation
    {
        return new FileOperation(
            $this->emberNexusConfiguration->getFileS3StorageBucket(),
            $this->storageService->getStorageBucketKey($elementId, $extension)
        );
    }
}
