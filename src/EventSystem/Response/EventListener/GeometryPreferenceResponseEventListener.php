<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Attribute\EndpointSupportsGeometryPreference;
use App\Service\ResponsePreferenceService;
use ReflectionException;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Endpoints which return geometries in the preferred format vary by `Prefer`, and name the applied preference in
 * `Preference-Applied` (RFC 7240).
 */
class GeometryPreferenceResponseEventListener
{
    public function __construct(
        private ResponsePreferenceService $responsePreferenceService,
    ) {
    }

    #[AsEventListener]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->supportsGeometryPreference($event->getRequest()->attributes->getString('_controller'))) {
            return;
        }
        $response = $event->getResponse();
        $response->setVary('Prefer', false);
        $preferenceApplied = $this->responsePreferenceService->getPreferenceApplied();
        if (null !== $preferenceApplied) {
            $response->headers->set('Preference-Applied', $preferenceApplied);
        }
    }

    private function supportsGeometryPreference(string $controller): bool
    {
        if (!str_contains($controller, '::')) {
            return false;
        }
        try {
            return count(ReflectionMethod::createFromMethodName($controller)->getAttributes(EndpointSupportsGeometryPreference::class)) > 0;
        } catch (ReflectionException) {
            return false;
        }
    }
}
