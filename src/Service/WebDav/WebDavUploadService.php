<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileNameService;
use App\Service\HeaderParseService;
use App\Service\UploadBodyLimitService;
use App\Service\UploadCreationService;
use App\Type\RelationElement;
use App\Type\Request\ResumableUploadRequest;
use App\Type\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * `PUT` of WebDAV: the body of the request is always the whole file, resumable upload headers are ignored. Access has
 * to be checked by the caller.
 */
class WebDavUploadService
{
    public function __construct(
        private UploadCreationService $uploadCreationService,
        private UploadBodyLimitService $uploadBodyLimitService,
        private HeaderParseService $headerParseService,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private FileNameService $fileNameService,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * The extension is taken from the file name, like for uploads of the file endpoints. A name without one keeps the
     * extension of the existing file.
     */
    public function replaceFile(NodeElementInterface|RelationElementInterface $element, string $fileName, Request $request): void
    {
        $elementId = $this->elementService->getElementId($element);
        $extension = $this->getExtension($fileName);
        if ('' === $extension && $this->elementService->hasFile($element)) {
            $extension = $this->elementService->getFileNameExtension($element);
        }
        $this->uploadCreationService->setElementFile(
            $element,
            $this->createUploadRequest($elementId, $request, $extension),
            $this->getDigestHeaderValues($request)
        );
    }

    /**
     * The name of the element is the whole path segment, including the extension.
     */
    public function createFile(Uuid $parentId, string $name, Request $request): Uuid
    {
        $elementId = Uuid::generate();
        $element = $this->createElementFromRawDataService->createElementFromRawData($elementId, 'File', rawData: ['name' => $name]);
        $this->uploadCreationService->addFileToNewElement(
            $element,
            $this->createUploadRequest($elementId, $request, $this->getExtension($name)),
            $this->getDigestHeaderValues($request)
        );

        $this->elementManager->create($element);
        $this->elementManager->create((new RelationElement())
            ->setId(Uuid::generate())
            ->setType('OWNS')
            ->setStart($parentId)
            ->setEnd($elementId));
        $this->elementManager->flush();

        $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($elementId));

        return $elementId;
    }

    private function getExtension(string $fileName): string
    {
        $fileName = $this->fileNameService->removeReservedCharactersFromFileName($fileName);

        return substr(pathinfo($fileName, PATHINFO_EXTENSION), 0, FileNameService::MAX_EXTENSION_LENGTH);
    }

    private function createUploadRequest(Uuid $elementId, Request $request, string $extension): ResumableUploadRequest
    {
        $contentLength = $this->headerParseService->getContentLengthFromHeaders($request->headers);

        return new ResumableUploadRequest(
            $elementId,
            $this->uploadBodyLimitService->boundContent($request->getContent(true), $contentLength),
            true,
            null,
            $contentLength,
            $extension
        );
    }

    /**
     * @return array<string, string>
     */
    private function getDigestHeaderValues(Request $request): array
    {
        $values = [];
        foreach (['Repr-Digest', 'Content-Digest'] as $headerName) {
            $value = $request->headers->get($headerName);
            if (null !== $value) {
                $values[$headerName] = $value;
            }
        }

        return $values;
    }
}
