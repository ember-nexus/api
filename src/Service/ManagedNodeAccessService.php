<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Schema\BuiltInSchemaProvider;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * Schemas, revisions and migrations have no owner, nobody gets access to them by creating them. Access to them is
 * given through the graph like everywhere else, but who may hand it out is decided by a capability: holders of
 * `schema.manage` may create access relations to them without having access themselves.
 */
class ManagedNodeAccessService
{
    public function __construct(
        private ElementTypeService $elementTypeService,
        private CapabilityService $capabilityService,
    ) {
    }

    public function holdsCapabilityOverNode(Uuid $nodeId): bool
    {
        if (!$this->capabilityService->hasEffectiveCapability(EmberNexusConfiguration::CAPABILITY_SCHEMA_MANAGE)) {
            return false;
        }

        return in_array($this->elementTypeService->resolveNodeLabel($nodeId), BuiltInSchemaProvider::MANAGED_LABELS, true);
    }
}
