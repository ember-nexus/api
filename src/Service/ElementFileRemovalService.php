<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementFileDelete\Event\ElementFileDeleteEvent;
use App\Factory\Type\S3\S3OperationFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Removes the binary of an element, the element itself stays.
 */
class ElementFileRemovalService
{
    public function __construct(
        private ElementFileDeletionService $elementFileDeletionService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private S3OperationFactory $s3OperationFactory,
    ) {
    }

    /**
     * The element must have a file.
     */
    public function removeFile(NodeElementInterface|RelationElementInterface $element): void
    {
        $elementId = $this->elementService->getElementId($element);
        $deleteFileOperation = $this->s3OperationFactory->createFileOperationFromElement($element);

        // graph first: a failed flush leaves the file untouched, a failed S3 delete only leaves an orphaned object
        $element->addProperty('file', null);
        $element->addProperty('hasFile', false);
        $this->elementManager->merge($element);
        $this->elementManager->flush();

        $this->elementFileDeletionService->deleteFile($deleteFileOperation, $elementId);

        $this->eventDispatcher->dispatch(new ElementFileDeleteEvent($elementId));
    }
}
