<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Service\Worker\WorkerPreferenceService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Names the preference `workers=deferred` in `Preference-Applied` if matching workers was deferred during the request.
 */
class WorkerPreferenceResponseEventListener
{
    public function __construct(
        private WorkerPreferenceService $workerPreferenceService,
    ) {
    }

    #[AsEventListener(priority: -10)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $applied = $this->workerPreferenceService->getPreferenceApplied();
        if (null === $applied) {
            return;
        }
        $response = $event->getResponse();
        $response->setVary('Prefer', false);
        // another header line, a list of preferences is the same as several lines (RFC 9110, 5.3)
        $response->headers->set('Preference-Applied', $applied, false);
    }
}
