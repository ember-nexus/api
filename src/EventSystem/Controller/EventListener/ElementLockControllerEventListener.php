<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\EndpointRespectsElementLock;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementTypeService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockParentService;
use App\Type\AccessType;
use App\Type\Uuid;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

use function Safe\preg_match;

/**
 * Locks also protect elements from the element and file endpoints of the API, see EndpointRespectsElementLock. These
 * endpoints have no way to submit a lock token yet, so they can't change a locked element, not even for the user who
 * holds the lock.
 *
 * Requests without access are not checked, so a lock does not reveal an element to users who can't see it, their
 * request is answered by the controller with 403 or 404.
 */
class ElementLockControllerEventListener
{
    private const array EXPLICIT_TYPES = ['File', 'Folder'];

    public function __construct(
        private ElementLockGuardService $elementLockGuardService,
        private ElementLockParentService $elementLockParentService,
        private ElementTypeService $elementTypeService,
        private AccessChecker $accessChecker,
        private AuthProvider $authProvider,
    ) {
    }

    // before the implicit lock of the request, which is taken at 320
    #[AsEventListener(priority: 330)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $attributes = $event->getAttributes(EndpointRespectsElementLock::class);
        if (0 === count($attributes)) {
            return;
        }
        /** @var EndpointRespectsElementLock $attribute */
        $attribute = $attributes[0];
        $request = $event->getRequest();
        $rawElementId = $request->attributes->get('id');
        if (!is_string($rawElementId)) {
            return;
        }
        $elementId = Uuid::fromString($rawElementId);
        // renditions belong to the file: writing or deleting one does not delete or add an element
        $isFileRequest = str_ends_with($request->getPathInfo(), '/file')
            || 1 === preg_match('#/rendition/[^/]+$#', $request->getPathInfo());
        $accessType = match (true) {
            $isFileRequest => AccessType::UPDATE,
            'DELETE' === $request->getMethod() => AccessType::DELETE,
            // `POST /<id>` adds a child to the element, which changes the members of a locked folder
            'POST' === $request->getMethod() => AccessType::CREATE,
            default => AccessType::UPDATE,
        };
        if (!$this->accessChecker->hasAccessToElement($this->authProvider->getUserId(), $elementId, $accessType)) {
            return;
        }
        if (AccessType::DELETE === $accessType) {
            // a locked folder keeps its members
            $this->elementLockGuardService->assertCanBeRemoved($elementId, $this->elementLockParentService->getFolderIds($elementId));
            // what only this element owns is deleted with it
            $this->elementLockGuardService->assertNoDescendantLocked($elementId);
        }
        if ($attribute->isOnlyForExplicitElements() && !in_array($this->elementTypeService->resolveNodeLabel($elementId), self::EXPLICIT_TYPES, true)) {
            return;
        }

        $this->elementLockGuardService->assertNotLocked($elementId);
    }
}
