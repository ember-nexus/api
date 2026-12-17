<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\WebDavEndpoint;
use App\Controller\WebDav\CopyWebDavController;
use App\Controller\WebDav\LockWebDavController;
use App\Controller\WebDav\MkcolWebDavController;
use App\Controller\WebDav\MoveWebDavController;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client401UnauthorizedExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\EtagService;
use App\Service\Lock\LockTokenService;
use App\Service\WebDav\WebDavIfHeaderEvaluator;
use App\Service\WebDav\WebDavPathService;
use App\Type\AccessType;
use App\Type\WebDav\WebDavNodeKind;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Resolves the path of WebDAV requests before the ETag listeners run, so that conditional requests on files work like
 * on `/<id>/file`: an existing file becomes the request attribute `id`; collections and not yet existing files have no
 * representation.
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
class WebDavPathControllerEventListener
{
    public const string ATTRIBUTE_PATH = '_webDavPath';

    public function __construct(
        private WebDavPathService $webDavPathService,
        private AuthProvider $authProvider,
        private LockTokenService $lockTokenService,
        private WebDavIfHeaderEvaluator $webDavIfHeaderEvaluator,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client401UnauthorizedExceptionFactory $client401UnauthorizedExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    // after the listeners which answer 403 for the whole endpoint, before ElementRequestLock and the ETag listeners
    #[AsEventListener(priority: 352)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || 0 === count($event->getAttributes(WebDavEndpoint::class))) {
            return;
        }
        $request = $event->getRequest();
        if (count($this->lockTokenService->getSubmittedTokens($request)) > LockTokenService::MAX_SUBMITTED_TOKENS) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Header 'If' must not contain more than %d lock tokens.", LockTokenService::MAX_SUBMITTED_TOKENS));
        }
        $isMkcol = $request->isMethod(MkcolWebDavController::METHOD);
        $createsElement = $isMkcol || $request->isMethod(Request::METHOD_PUT) || $request->isMethod(LockWebDavController::METHOD);
        try {
            $path = $this->webDavPathService->resolve($request, $this->authProvider->getUserId(), $createsElement);
        } catch (Client404NotFoundException $exception) {
            if ($this->authProvider->isAnonymous() && !$this->webDavPathService->canReadRoot($request, $this->authProvider->getUserId())) {
                // the anonymous user is denied: 401 makes clients ask for credentials, see WebDavAuthenticationChallengeExceptionEventListener
                throw $this->client401UnauthorizedExceptionFactory->createFromTemplate();
            }
            if (!$createsElement) {
                throw $exception;
            }
            // the last segment may be missing for PUT, MKCOL and LOCK, so it is the parent which does not exist (or can't be read)
            throw $this->client409ConflictExceptionFactory->createFromDetail(sprintf('The parent collection of the %s does not exist.', $isMkcol ? 'folder' : 'file'));
        }
        $request->attributes->set(self::ATTRIBUTE_PATH, $path);
        $this->webDavIfHeaderEvaluator->assertHolds($request, $path, $this->authProvider->getUserId());

        $element = $path->getLastElement();
        if ($path->isNew() || $path->isCollection() || null === $element) {
            $request->attributes->set(EtagService::ATTRIBUTE_WITHOUT_REPRESENTATION, true);

            return;
        }
        $request->attributes->set('id', $element->id->toString());
        if ($request->isMethod(MoveWebDavController::METHOD) || $request->isMethod(CopyWebDavController::METHOD)) {
            // what a move or copy needs depends on its destination, the controller checks it; conditions only need read access
            $request->attributes->set(EtagService::ATTRIBUTE_ACCESS_TYPE, AccessType::READ);
        }
        if ($request->isMethod(Request::METHOD_DELETE) && WebDavNodeKind::FILE === $element->kind) {
            // deleting a file deletes the element, unlike `DELETE /<id>/file`, which only needs to update it
            $request->attributes->set(EtagService::ATTRIBUTE_ACCESS_TYPE, AccessType::DELETE);
        }
    }
}
