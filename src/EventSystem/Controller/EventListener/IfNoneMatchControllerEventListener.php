<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsEtag;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Service\EtagService;
use App\Type\Response\NotModifiedResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

class IfNoneMatchControllerEventListener
{
    public function __construct(
        private EtagService $etagService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
    ) {
    }

    // RFC 9110, Section 13.2.2: If-Match is evaluated first, so this needs a lower priority than
    // IfMatchControllerEventListener
    #[AsEventListener(priority: 128)]
    public function onKernelController(ControllerEvent $event): void
    {
        $attributes = $event->getAttributes(EndpointSupportsEtag::class);
        if (0 === count($attributes)) {
            return;
        }
        $this->assertEtagCountIsWithinLimit($event);
        $currentRequestEtag = $this->etagService->getCurrentRequestEtag();
        if (null === $currentRequestEtag) {
            return;
        }
        if (!$event->getRequest()->headers->has('If-None-Match')) {
            return;
        }
        $rawEtags = $event->getRequest()->headers->get('If-None-Match');
        if (null === $rawEtags || '' === $rawEtags) {
            return;
        }
        $rawEtags = explode(',', $rawEtags);
        $etags = [];
        $matchesAnyEtag = false;
        foreach ($rawEtags as $rawEtag) {
            $rawEtag = trim($rawEtag);
            if ('*' === $rawEtag) {
                // matches every current representation; an endpoint without one has no current ETag and never gets here
                $matchesAnyEtag = true;
                continue;
            }
            // The comparison with the stored ETag uses the weak comparison algorithm, meaning two files are
            // considered identical if the content is equivalent — they don't have to be identical byte by byte.
            // For example, two pages that differ by their creation date in the footer would still be considered
            // identical.
            if (str_starts_with($rawEtag, 'W/')) {
                $rawEtag = substr($rawEtag, 2);
            }
            $rawEtag = trim($rawEtag, '"');
            $etags[] = $rawEtag;
        }
        if ($matchesAnyEtag || in_array($currentRequestEtag->getEtag(), $etags, true)) {
            if (in_array($event->getRequest()->getMethod(), ['GET', 'HEAD'], true)) {
                $event->setController(function () {
                    return new NotModifiedResponse();
                });

                return;
            }
            throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate();
        }
    }

    private function assertEtagCountIsWithinLimit(ControllerEvent $event): void
    {
        $rawEtags = $event->getRequest()->headers->get('If-None-Match');
        if (null === $rawEtags) {
            return;
        }
        $count = count(array_filter(
            explode(',', $rawEtags),
            fn (string $rawEtag): bool => '' !== trim($rawEtag)
        ));
        if ($count > EtagService::MAX_ETAGS_PER_HEADER) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Header 'If-None-Match' must not contain more than %d ETags, got %d.", EtagService::MAX_ETAGS_PER_HEADER, $count));
        }
    }
}
