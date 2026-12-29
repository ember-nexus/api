<?php

declare(strict_types=1);

namespace App\Controller\File;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointRespectsElementLock;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Helper\Regex;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileCreationLockService;
use App\Service\UploadCreationService;
use App\Service\UploadService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PostElementFileController extends AbstractController
{
    public function __construct(
        private ElementAccessGuardService $elementAccessGuardService,
        private AuthProvider $authProvider,
        private UploadCreationService $uploadCreationService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private FileCreationLockService $fileCreationLockService,
        private UploadService $uploadService,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(
        requestHeaders: ['Content-Disposition', 'Content-Digest', 'Repr-Digest', 'Upload-Complete', 'Upload-Length'],
        exposedHeaders: ['Location', 'Upload-Complete', 'Upload-Length', 'Upload-Limit', 'Upload-Offset'],
    )]
    #[EndpointRespectsElementLock]
    #[EndpointSupportsIdempotencyKey(fingerprintBody: false)]
    #[Route(
        '/{id}/file',
        name: 'post-element-file',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['POST']
    )]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function postElementFile(string $id, Request $request): Response
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::UPDATE);

        // POST creates the file: only one creation per element at a time, the lock is released as soon as the request
        // ends (also on errors), or expires on its own if the process dies
        $lockToken = $this->fileCreationLockService->acquire($elementId);
        if (null === $lockToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently creating the file of element with id '%s'.", $elementId->toString()));
        }

        try {
            $element = $this->elementManager->getElementOrFail($elementId);
            if ($this->elementService->hasFile($element)) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Element with id '%s' already has an associated file; can not create new file. Delete existing file first or replace it with PUT.", $element->getId()?->toString() ?? 'missing element id'));
            }
            if ($this->uploadService->hasUploadsTargeting($elementId)) {
                throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("An upload for element with id '%s' is in progress; can not create new file. Finish or delete the upload first.", $elementId->toString()));
            }

            return $this->uploadCreationService->handleUploadCreationFromRequest($elementId, $request);
        } finally {
            $this->fileCreationLockService->release($elementId, $lockToken);
        }
    }
}
