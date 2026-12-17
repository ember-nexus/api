<?php

declare(strict_types=1);

namespace App\Controller\WebDav;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\WebDavEndpoint;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\CapabilityService;
use App\Service\ElementAccessGuardService;
use App\Service\Lock\ElementLockService;
use App\Service\Lock\LockTokenService;
use App\Type\AccessType;
use App\Type\Response\NoContentResponse;
use App\Type\WebDav\WebDavResolvedPath;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UNLOCK (RFC 4918, section 9.11) removes the lock whose token is in the header `Lock-Token`. Only the user who took
 * the lock may remove it, and users with the capability `lock.unlock`.
 */
class UnlockWebDavController extends AbstractController
{
    public const string METHOD = 'UNLOCK';

    public function __construct(
        private AuthProvider $authProvider,
        private ElementAccessGuardService $elementAccessGuardService,
        private ElementLockService $elementLockService,
        private LockTokenService $lockTokenService,
        private CapabilityService $capabilityService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Lock-Token'])]
    #[Route(
        '/webdav/{path}',
        name: 'unlock-webdav',
        requirements: [
            'path' => '.+',
        ],
        methods: [self::METHOD]
    )]
    #[WebDavEndpoint]
    public function unlockWebDav(Request $request): NoContentResponse
    {
        /** @var WebDavResolvedPath $path */
        $path = $request->attributes->get(WebDavPathControllerEventListener::ATTRIBUTE_PATH);
        $token = $this->lockTokenService->getLockTokenHeader($request);
        if (null === $token) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("An UNLOCK request needs the header 'Lock-Token' with the token of the lock, e.g. '<opaquelocktoken:…>'.");
        }
        $elementId = $path->getLastId();
        // users who lost write access may still release their locks, reading is enough
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $elementId, AccessType::READ);
        // RFC 4918, section 9.11: any URL within the scope of a lock may be used to remove it
        foreach ($this->elementLockService->getEffectiveLocks($elementId) as $lock) {
            if ($lock->token !== $token) {
                continue;
            }
            $isOwner = $lock->userId->toString() === $this->authProvider->getUserId()->toString();
            if (!$isOwner && !$this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_LOCK_UNLOCK)) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate('The lock belongs to another user. Only they, or users with the capability lock.unlock, can remove it.');
            }
            $this->elementLockService->remove($lock->elementId ?? $elementId, $token);

            return new NoContentResponse();
        }

        // RFC 4918, section 9.11.1: the token does not match a lock of the resource
        throw $this->client409ConflictExceptionFactory->createFromDetail('The lock token does not belong to an active lock of this path.');
    }
}
