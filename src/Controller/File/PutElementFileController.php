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
use App\Service\FileCreationLockService;
use App\Service\UploadCreationService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PutElementFileController extends AbstractController
{
    public function __construct(
        private ElementAccessGuardService $elementAccessGuardService,
        private AuthProvider $authProvider,
        private UploadCreationService $uploadCreationService,
        private FileCreationLockService $fileCreationLockService,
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
        name: 'put-element-file',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['PUT']
    )]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function putElementFile(string $id, Request $request): Response
    {
        $elementId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::UPDATE);

        // parallel PUT requests may race each other, but not a running POST which creates the file
        if ($this->fileCreationLockService->isLocked($elementId)) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently creating the file of element with id '%s'.", $elementId->toString()));
        }

        return $this->uploadCreationService->handleUploadCreationFromRequest($elementId, $request);
    }
}
