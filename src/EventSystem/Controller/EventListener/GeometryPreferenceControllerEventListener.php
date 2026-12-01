<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsGeometryPreference;
use App\Service\ResponsePreferenceService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Reads the header `Prefer` for endpoints which support it. Runs before the ETag of the request is calculated, as the
 * ETag names the format of the response.
 */
class GeometryPreferenceControllerEventListener
{
    public function __construct(
        private ResponsePreferenceService $responsePreferenceService,
    ) {
    }

    #[AsEventListener(priority: 512)]
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || 0 === count($event->getAttributes(EndpointSupportsGeometryPreference::class))) {
            return;
        }
        $this->responsePreferenceService->applyFromRequest($event->getRequest());
    }
}
