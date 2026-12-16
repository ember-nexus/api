<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client405MethodNotAllowedExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client415UnsupportedMediaTypeExceptionFactory;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavFolderCreationService;
use App\Service\WebDav\WebDavPathService;
use App\Type\AccessType;
use App\Type\Response\CreatedResponse;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use function Safe\stream_get_contents;

/**
 * MKCOL (RFC 4918, section 9.3) creates one folder, an element of the type `Folder`, below an existing collection.
 */
class MkcolWebDavController extends AbstractController
{
    public const string METHOD = 'MKCOL';

    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private WebDavPathService $webDavPathService,
        private WebDavCreationLockService $webDavCreationLockService,
        private ElementLockGuardService $elementLockGuardService,
        private WebDavFolderCreationService $webDavFolderCreationService,
        private Client405MethodNotAllowedExceptionFactory $client405MethodNotAllowedExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client415UnsupportedMediaTypeExceptionFactory $client415UnsupportedMediaTypeExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['If'], exposedHeaders: ['Location'])]
    #[Route(
        '/webdav/{path}',
        name: 'mkcol-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    public function mkcolWebDav(Request $request): CreatedResponse
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $target = $path->getLastElement();
        if (!$path->isNew()) {
            // `Allow` names the methods of this path. Unlike the answer to `OPTIONS`, which lists the methods of the route for
            // every path, it excludes MKCOL; the root of a path exists as well and is a collection
            $allow = null !== $target && !$target->kind->isCollection()
                ? 'COPY, DELETE, GET, HEAD, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, PUT, UNLOCK'
                : 'COPY, DELETE, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, UNLOCK';
            throw $this->client405MethodNotAllowedExceptionFactory->createFromTemplate()->setHeaders(['Allow' => $allow]);
        }
        $userId = $this->authProvider->getUserId();
        $parentId = $path->getLastId();
        $name = (string) $path->newName;
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::CREATE);
        $this->elementLockGuardService->assertCanModify($userId, $parentId, $request);
        if ($this->hasBody($request)) {
            throw $this->client415UnsupportedMediaTypeExceptionFactory->createFromDetail('The request must not have a body.');
        }

        // two requests must not create the same folder twice
        $lockToken = $this->webDavCreationLockService->acquire($parentId, $name);
        if (null === $lockToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Another request is currently creating this folder.');
        }
        try {
            if (!$this->webDavPathService->resolve($request, $userId, true)->isNew()) {
                throw $this->client409ConflictExceptionFactory->createFromDetail('The folder was created by another request in the meantime.');
            }
            $this->webDavFolderCreationService->createFolder($parentId, $name);
        } finally {
            $this->webDavCreationLockService->release($parentId, $name, $lockToken);
        }

        return new CreatedResponse('/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$path->getCanonicalPath().'/');
    }

    private function hasBody(Request $request): bool
    {
        $contentLength = $request->headers->get('Content-Length');
        if (null !== $contentLength && ctype_digit($contentLength)) {
            return (int) $contentLength > 0;
        }

        // chunked bodies have no length: one byte is enough to know
        return '' !== stream_get_contents($request->getContent(true), 1);
    }
}
