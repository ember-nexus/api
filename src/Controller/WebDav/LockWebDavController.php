<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client405MethodNotAllowedExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockService;
use App\Service\Lock\ElementLockTreeService;
use App\Service\Lock\LockTokenService;
use App\Service\UploadService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavDeletionService;
use App\Service\WebDav\WebDavLockRequestParser;
use App\Service\WebDav\WebDavLockXmlWriter;
use App\Service\WebDav\WebDavPathService;
use App\Service\WebDav\WebDavUploadService;
use App\Service\WebDav\WebDavXmlBodyReader;
use App\Type\AccessType;
use App\Type\Lock\ElementLock;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * LOCK (RFC 4918, section 9.10) takes an exclusive or shared write lock, creates an empty file if the path does not
 * exist yet, or, without a body, refreshes the lock whose token is in the `If` header. Locks of files have depth 0, locks
 * of folders depth 0 or infinity.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class LockWebDavController extends AbstractController
{
    public const string METHOD = 'LOCK';

    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockService $elementLockService,
        private ElementLockGuardService $elementLockGuardService,
        private LockTokenService $lockTokenService,
        private WebDavXmlBodyReader $webDavXmlBodyReader,
        private WebDavLockRequestParser $webDavLockRequestParser,
        private WebDavLockXmlWriter $webDavLockXmlWriter,
        private WebDavPathService $webDavPathService,
        private WebDavCreationLockService $webDavCreationLockService,
        private WebDavUploadService $webDavUploadService,
        private UploadService $uploadService,
        private WebDavDeletionService $webDavDeletionService,
        private ElementLockTreeService $elementLockTreeService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client405MethodNotAllowedExceptionFactory $client405MethodNotAllowedExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
        private Client423LockedExceptionFactory $client423LockedExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Depth', 'If', 'Timeout'], exposedHeaders: ['Lock-Token'])]
    #[Route(
        '/webdav/{path}',
        name: 'lock-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    public function lockWebDav(Request $request): Response
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $userId = $this->authProvider->getUserId();
        $body = $this->webDavXmlBodyReader->readBody($request, self::METHOD);
        if ('' === trim($body)) {
            return $this->refreshLock($request, $path, $userId);
        }
        // RFC 4918, section 9.10.3: without the header the depth is infinity; only folders have something below them
        $infinite = '0' !== $this->getDepth($request) && !$path->isNew() && $path->isCollection();
        /** @var non-empty-string $body */
        $lockRequest = $this->webDavLockRequestParser->parse($body);
        $timeout = $this->lockTokenService->getRequestedTimeout($request);

        if ($path->isNew()) {
            $elementId = $this->createEmptyFile($request, $path, $userId);
            $status = Response::HTTP_CREATED;
        } else {
            $elementId = $path->getLastId();
            $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::UPDATE);
            $status = Response::HTTP_OK;
        }
        $root = '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$path->getCanonicalPath();
        $lock = $this->elementLockService->create($elementId, $userId, $lockRequest->scope, $lockRequest->owner, $timeout, $infinite, $root);
        if (null === $lock) {
            if ($path->isNew()) {
                // the empty file was created for this lock only
                $this->webDavDeletionService->delete($elementId, WebDavNodeKind::FILE);
            }
            throw $this->client423LockedExceptionFactory->createFromDetail('The element is already locked, an exclusive lock needs an element without locks and a shared lock one without an exclusive lock. Locks of depth infinity also count the elements below.');
        }

        // uploads which were started before the lock must not replace the file of the element later
        $this->uploadService->failUnfinishedUploadsTargeting($elementId, 'The element was locked, the upload was stopped.');
        if ($infinite) {
            $this->uploadService->failUnfinishedUploadsOfTargets(
                fn (array $targetIds): array => array_values(array_intersect($targetIds, $this->elementLockTreeService->getDescendantIds($elementId))),
                'A folder above the element was locked, the upload was stopped.'
            );
        }

        return $this->createResponse($lock, $path, $status);
    }

    private function refreshLock(Request $request, WebDavResolvedPath $path, Uuid $userId): Response
    {
        if ($path->isNew()) {
            throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate('The path does not exist, so there is no lock which could be refreshed.');
        }
        $elementId = $path->getLastId();
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $elementId, AccessType::READ);
        $submitted = $this->lockTokenService->getSubmittedTokens($request);
        foreach ($this->elementLockService->getEffectiveLocks($elementId) as $lock) {
            if ($lock->userId->toString() === $userId->toString() && in_array($lock->token, $submitted, true)) {
                $refreshed = $this->elementLockService->refresh($lock->elementId ?? $elementId, $lock->token, $this->lockTokenService->getRequestedTimeout($request));
                if (null !== $refreshed) {
                    return $this->createResponse($refreshed, $path, Response::HTTP_OK);
                }
            }
        }

        throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate("A LOCK request without a body refreshes a lock: its token has to be submitted in the header 'If', and the lock must still exist.");
    }

    private function getDepth(Request $request): string
    {
        $depth = strtolower(trim((string) $request->headers->get('Depth')));
        if (!in_array($depth, ['', '0', 'infinity'], true)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The header 'Depth' must be 0 or infinity.");
        }

        return $depth;
    }

    /**
     * A lock on a name which does not exist creates an empty file with that name, RFC 4918 section 9.10.4.
     */
    private function createEmptyFile(Request $request, WebDavResolvedPath $path, Uuid $userId): Uuid
    {
        if ($path->hadTrailingSlash) {
            throw $this->client405MethodNotAllowedExceptionFactory->createFromTemplate()->setHeaders(['Allow' => 'OPTIONS']);
        }
        $parentId = $path->getLastId();
        $name = (string) $path->newName;
        $this->elementAccessGuardService->assertHasAccessToElement($userId, $parentId, AccessType::CREATE);
        $this->elementLockGuardService->assertCanModify($userId, $parentId, $request);

        $creationToken = $this->webDavCreationLockService->acquire($parentId, $name);
        if (null === $creationToken) {
            throw $this->client409ConflictExceptionFactory->createFromDetail('Another request is currently creating this file.');
        }
        try {
            if (!$this->webDavPathService->resolve($request, $userId, true)->isNew()) {
                throw $this->client409ConflictExceptionFactory->createFromDetail('The file was created by another request in the meantime.');
            }
            $emptyBody = Request::create('/', 'PUT', server: ['CONTENT_TYPE' => 'application/octet-stream', 'CONTENT_LENGTH' => '0'], content: '');

            return $this->webDavUploadService->createFile($parentId, $name, $emptyBody);
        } finally {
            $this->webDavCreationLockService->release($parentId, $name, $creationToken);
        }
    }

    private function createResponse(ElementLock $lock, WebDavResolvedPath $path, int $status): Response
    {
        $href = '/'.ltrim(WebDavPathService::DEFAULT_URL_PREFIX, '/').'/'.$path->getCanonicalPath();

        return new Response(
            $this->webDavLockXmlWriter->buildLockResponse($lock, $href),
            $status,
            ['Content-Type' => 'application/xml; charset=utf-8', 'Lock-Token' => '<'.$lock->token.'>']
        );
    }
}
