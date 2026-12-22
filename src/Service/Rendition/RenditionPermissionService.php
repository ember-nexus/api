<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Service\CapabilityService;
use App\Service\ElementAccessGuardService;
use App\Type\AccessType;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * Writing and deleting renditions needs update access to the element and the capability `rendition.write` (all names)
 * or `rendition.write.<name>` (one name). Requests with the JWT of a job do not need the capability for the elements
 * of the job, the scope of the job is the permission.
 */
class RenditionPermissionService
{
    public function __construct(
        private AuthProvider $authProvider,
        private CapabilityService $capabilityService,
        private ElementAccessGuardService $elementAccessGuardService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    public function assertMayWrite(Uuid $elementId, string $renditionName): void
    {
        $this->elementAccessGuardService->assertHasAccessToElement($this->authProvider->getUserId(), $elementId, AccessType::UPDATE);
        if ($this->mayWriteWithoutCapability($elementId) || $this->hasWriteCapability($renditionName)) {
            return;
        }

        throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("Writing the rendition '%s' requires the capability '%s' or '%s%s'.", $renditionName, EmberNexusConfiguration::CAPABILITY_RENDITION_WRITE, EmberNexusConfiguration::CAPABILITY_RENDITION_WRITE_PREFIX, $renditionName));
    }

    public function hasWriteCapability(string $renditionName): bool
    {
        $capabilities = $this->capabilityService->getEffectiveCapabilities();

        return $capabilities->contains(EmberNexusConfiguration::CAPABILITY_RENDITION_WRITE)
            || $capabilities->contains(EmberNexusConfiguration::CAPABILITY_RENDITION_WRITE_PREFIX.$renditionName);
    }

    private function mayWriteWithoutCapability(Uuid $elementId): bool
    {
        $jobScope = $this->authProvider->getJobScope();

        return null !== $jobScope && $jobScope->contains($elementId);
    }
}
