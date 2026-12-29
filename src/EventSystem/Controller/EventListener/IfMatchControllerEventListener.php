<?php

declare(strict_types=1);

namespace App\EventSystem\Controller\EventListener;

use App\Attribute\EndpointSupportsEtag;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Service\EtagService;
use App\Service\ResponsePreferenceService;
use App\Type\Etag;
use App\Type\EtagType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

class IfMatchControllerEventListener
{
    public function __construct(
        private EtagService $etagService,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
    ) {
    }

    // RFC 9110, Section 13.2.2: If-Match is evaluated before If-None-Match, so this needs a higher priority than
    // IfNoneMatchControllerEventListener (a failing If-Match must win with 412 even if If-None-Match would match)
    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    #[AsEventListener(priority: 192)]
    public function onKernelController(ControllerEvent $event): void
    {
        $attributes = $event->getAttributes(EndpointSupportsEtag::class);
        if (0 === count($attributes)) {
            return;
        }
        $this->assertEtagCountIsWithinLimit($event);
        $currentRequestEtag = $this->etagService->getCurrentRequestEtag();
        if (!$event->getRequest()->headers->has('If-Match')) {
            return;
        }
        if (null === $currentRequestEtag) {
            // An element without file has no file representation, so nothing can match If-Match (RFC 9110). For other
            // types a missing ETag means 'not calculable', e.g. too large collections, which has to be ignored.
            $attribute = $attributes[0];
            /**
             * @var EndpointSupportsEtag $attribute
             */
            if (EtagType::FILE === $attribute->getEtagType()) {
                throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate();
            }
            // a schema which does not exist yet (PUT /schema/<type>) has no representation either
            if (in_array($attribute->getEtagType(), [EtagType::SCHEMA, EtagType::WORKER, EtagType::RENDITION], true)) {
                throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate();
            }

            return;
        }
        $rawEtags = $event->getRequest()->headers->get('If-Match');
        if (null === $rawEtags || '' === $rawEtags) {
            return;
        }
        $rawEtags = explode(',', $rawEtags);
        $etags = [];
        foreach ($rawEtags as $rawEtag) {
            $rawEtag = trim($rawEtag);
            if ('*' === $rawEtag) {
                // matches every current representation, and there is one as the current ETag is not null
                return;
            }
            if (str_starts_with($rawEtag, 'W/')) {
                // If a listed ETag has the W/ prefix indicating a weak entity tag, this comparison algorithm will never match it.
                continue;
            }
            $rawEtag = trim($rawEtag, '"');
            $etags[] = $rawEtag;
            // the ETag of another representation of the same state, e.g. with geometries as WKT or the reduced view
            // of schema related nodes, see EtagService; the suffixes can be combined, `abc-min-wkt`
            $stripped = $rawEtag;
            do {
                $changed = false;
                foreach (ResponsePreferenceService::ETAG_VARIANTS as $variant) {
                    if (str_ends_with($stripped, '-'.$variant)) {
                        $stripped = substr($stripped, 0, -strlen('-'.$variant));
                        $etags[] = $stripped;
                        $changed = true;
                    }
                }
            } while ($changed);
        }
        if (!in_array($currentRequestEtag->getEtag(), $etags, true)) {
            throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate();
        }
    }

    private function assertEtagCountIsWithinLimit(ControllerEvent $event): void
    {
        $rawEtags = $event->getRequest()->headers->get('If-Match');
        if (null === $rawEtags) {
            return;
        }
        $count = count(array_filter(
            explode(',', $rawEtags),
            fn (string $rawEtag): bool => '' !== trim($rawEtag)
        ));
        if ($count > EtagService::MAX_ETAGS_PER_HEADER) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Header 'If-Match' must not contain more than %d ETags, got %d.", EtagService::MAX_ETAGS_PER_HEADER, $count));
        }
    }
}
