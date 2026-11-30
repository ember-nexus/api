<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\RequiresCapability;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Service\CapabilityService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Enforces {@see RequiresCapability}: endpoints check capabilities, never role names. All capabilities of all
 * attributes of the endpoint are required; a request without one of them is answered with 403.
 */
class RequiresCapabilityControllerEventListener
{
    public function __construct(
        private CapabilityService $capabilityService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    #[AsEventListener(priority: 380)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $attributes = $event->getAttributes(RequiresCapability::class);
        if (0 === count($attributes)) {
            return;
        }
        $effectiveCapabilities = $this->capabilityService->getEffectiveCapabilities();
        foreach ($attributes as $attribute) {
            /** @var RequiresCapability $attribute */
            if (!$effectiveCapabilities->contains($attribute->getCapability())) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf("This endpoint requires the capability '%s'.", $attribute->getCapability()));
            }
        }
    }
}
