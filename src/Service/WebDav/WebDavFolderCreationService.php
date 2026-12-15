<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Type\RelationElement;
use App\Type\Uuid;

/**
 * `MKCOL` of WebDAV: creates an element of the type `Folder`, owned by its parent. Access has to be checked by the
 * caller.
 */
class WebDavFolderCreationService
{
    public function __construct(
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private ElementManager $elementManager,
    ) {
    }

    /**
     * The name of the element is the whole path segment.
     */
    public function createFolder(Uuid $parentId, string $name): Uuid
    {
        $elementId = Uuid::generate();
        $element = $this->createElementFromRawDataService->createElementFromRawData($elementId, 'Folder', rawData: ['name' => $name]);

        $this->elementManager->create($element);
        $this->elementManager->create((new RelationElement())
            ->setId(Uuid::generate())
            ->setType('OWNS')
            ->setStart($parentId)
            ->setEnd($elementId));
        $this->elementManager->flush();

        return $elementId;
    }
}
