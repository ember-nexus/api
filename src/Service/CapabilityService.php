<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Server500LogicErrorException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Security\AuthProvider;
use App\Type\CapabilitySet;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * Decides which capabilities a request has.
 *
 * The effective capabilities of a request are the capabilities of its token, limited to the capabilities the user
 * currently holds through its roles. They are evaluated on every request, so removing a role takes effect immediately
 * for all existing tokens.
 */
class CapabilityService
{
    public function __construct(
        private AuthProvider $authProvider,
        private UserRoleService $userRoleService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    /**
     * @throws Server500LogicErrorException
     */
    public function getEffectiveCapabilities(): CapabilitySet
    {
        // short circuit: requests without token and the anonymous user never have capabilities, even if the data of
        // the instance was manipulated to give them some
        if ($this->authProvider->isAnonymous() || null === $this->authProvider->getTokenId()) {
            return CapabilitySet::empty();
        }
        $userId = $this->authProvider->getUserId();
        if ($this->userRoleService->isAnonymousUser($userId)) {
            return CapabilitySet::empty();
        }

        return $this->userRoleService->getUserCapabilities($userId)->intersect($this->authProvider->getTokenCapabilities());
    }

    public function hasEffectiveCapability(string $capability): bool
    {
        return $this->getEffectiveCapabilities()->contains($capability);
    }

    /**
     * Validates the capabilities which are requested for a new token of the user.
     *
     * @param mixed $requestedCapabilities value of the request, expected to be a list of capability names
     *
     * @return list<string>
     *
     * @throws Client400BadContentException if the value is malformed, contains the wildcard or unknown capabilities
     * @throws Client403ForbiddenException  if the user does not hold a requested capability
     */
    public function validateRequestedTokenCapabilities(mixed $requestedCapabilities, Uuid $userId): array
    {
        if (!is_array($requestedCapabilities) || !array_is_list($requestedCapabilities)) {
            throw $this->client400BadContentExceptionFactory->createFromTemplate('capabilities', 'list of strings', $requestedCapabilities);
        }
        $capabilities = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($requestedCapabilities as $capability) {
            if (!is_string($capability)) {
                throw $this->client400BadContentExceptionFactory->createFromTemplate('capabilities', 'list of strings', $requestedCapabilities);
            }
            if (EmberNexusConfiguration::CAPABILITY_WILDCARD === $capability) {
                throw $this->client400BadContentExceptionFactory->createFromDetail("The wildcard capability '*' can not be requested for tokens, every capability must be named explicitly.");
            }
            if (!in_array($capability, EmberNexusConfiguration::BUILT_IN_CAPABILITIES, true)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unknown capability '%s'.", $capability));
            }
            $capabilities[] = $capability;
        }
        $capabilities = array_values(array_unique($capabilities));

        $userCapabilities = $this->userRoleService->getUserCapabilities($userId);
        foreach ($capabilities as $capability) {
            if (!$userCapabilities->contains($capability)) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("The user does not hold the capability '%s'.", $capability));
            }
        }

        return $capabilities;
    }
}
