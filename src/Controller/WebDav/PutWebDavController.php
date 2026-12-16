<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsEtag;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client405MethodNotAllowedExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\ElementManager;
use App\Service\FileCreationLockService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavPathService;
use App\Service\WebDav\WebDavUploadService;
use App\Type\AccessType;
use App\Type\EtagType;
use App\Type\Response\CreatedResponse;
use App\Type\Response\NoContentResponse;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavResolvedPath;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class PutWebDavController extends AbstractController
{
    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementManager $elementManager,
        private WebDavUploadService $webDavUploadService,
        private WebDavPathService $webDavPathService,
        private WebDavCreationLockService $webDavCreationLockService,
        private ElementLockGuardService $elementLockGuardService,
        private FileCreationLockService $fileCreationLockService,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client405MethodNotAllowedExceptionFactory $client405MethodNotAllowedExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Content-Digest', 'Content-Range', 'If', 'Repr-Digest'])]
    #[Route(
        '/webdav/{path}',
        name: 'put-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: ['PUT']
    )]
    #[WebDavEndpoint]
    #[EndpointSupportsEtag(EtagType::FILE)]
    public function putWebDav(Request $request): Response
    {
        // RFC 9110, section 14.4: a partial body must not replace the whole file
        if ($request->headers->has('Content-Range')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("Header 'Content-Range' is not supported, the body has to be the whole file.");
        }
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        if ($path->isNew()) {
            return $this->createFile($path, $request);
        }

        return $this->replaceFile($path, $request);
    }

    private function createFile(WebDavResolvedPath $path, Request $request): CreatedResponse
    {
        // a trailing slash names a collection
        if ($path->hadTrailingSlash) {
            throw $this->client405MethodNotAllowedExceptionFactory->createFromTemplate()->setHeaders(['Allow' => 'OPTIONS']);
        }
        $userId = $this->authProvider->getUserId();
        $parentId = $path->getLastId();
        $name = (string) $path->newName;
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::CREATE);
        $this->elementLockGuardService->assertCanModify($userId, $parentId, $request);

        // two requests must not create the same file twice
        $lockToken = $this->webDavCreationLockService->acquire($parentId, $name);
        if (null === $lockToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Another request is currently creating this file.');
        }
        try {
            if (!$this->webDavPathService->resolve($request, $userId, true)->isNew()) {
                throw $this->client409ConflictExceptionFactory->createFromDetail('The file was created by another request in the meantime.');
            }
            $this->webDavUploadService->createFile($parentId, $name, $request);
        } finally {
            $this->webDavCreationLockService->release($parentId, $name, $lockToken);
        }

        return new CreatedResponse();
    }

    private function replaceFile(WebDavResolvedPath $path, Request $request): NoContentResponse
    {
        $target = $path->getLastElement();
        if ($path->isCollection() || null === $target) {
            throw $this->client405MethodNotAllowedExceptionFactory->createFromTemplate()->setHeaders(['Allow' => 'DELETE, OPTIONS']);
        }
        $userId = $this->authProvider->getUserId();
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $target->id, AccessType::UPDATE);
        $this->elementLockGuardService->assertCanModify($userId, $target->id, $request);
        if (WebDavNodeKind::IMPLICIT_FILE === $target->kind && $this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Implicit files and folders are read only in WebDAV.');
        }
        if ($this->fileCreationLockService->isLocked($target->id)) {
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf("Another request is currently creating the file of element with id '%s'.", $target->id->toString()));
        }
        $this->webDavUploadService->replaceFile($this->elementManager->getElementOrFail($target->id), $target->segment, $request);

        return new NoContentResponse();
    }
}
