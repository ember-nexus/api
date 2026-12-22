<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Service\ElementFileResponseService;
use App\Service\ElementManager;
use App\Type\Response\NoContentResponse;
use App\Type\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /<id>/rendition/<name>`: serves the rendition, or asks the rendition workers for it and answers 202.
 * Access has to be checked by the caller.
 */
class RenditionReadService
{
    public function __construct(
        private ElementManager $elementManager,
        private RenditionDefinitionService $renditionDefinitionService,
        private RenditionService $renditionService,
        private RenditionJobService $renditionJobService,
        private RenditionMetricsService $renditionMetricsService,
        private ElementFileResponseService $elementFileResponseService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    public function createResponse(Uuid $elementId, string $name, Request $request): Response
    {
        if (!$this->renditionDefinitionService->exists($name)) {
            $this->notFound($name);
        }
        $element = $this->elementManager->getElementOrFail($elementId);
        if (!$element->hasProperty('hasFile') || true !== $element->getProperty('hasFile')) {
            $this->notFound($name);
        }

        $metadata = $this->renditionService->getRenditionMetadata($element, $name);
        if (null !== $metadata) {
            $extension = is_string($metadata['extension'] ?? null) ? $metadata['extension'] : '';
            $mimeType = is_string($metadata['mimeType'] ?? null) && '' !== $metadata['mimeType'] ? $metadata['mimeType'] : null;
            $hash = is_string($metadata['hash'] ?? null) ? $metadata['hash'] : '';
            $response = $this->elementFileResponseService->createResponseFromFileOperation(
                $this->renditionService->createFileOperation($elementId, $name, $extension),
                $request,
                '' === $extension ? $name : $name.'.'.$extension,
                $mimeType,
                str_starts_with($hash, 'sha256:') ? $this->elementFileResponseService->getDigestHeaderValueFromHexHash(substr($hash, 7)) : null,
            );
            $this->renditionMetricsService->record($name, RenditionMetricsService::SERVED);

            return $response;
        }

        $jobs = $this->renditionJobService->enqueueForElement($element);
        if (0 === $jobs['matched']) {
            $this->notFound($name);
        }
        $this->renditionMetricsService->record($name, RenditionMetricsService::ENQUEUED);

        return new NoContentResponse('', Response::HTTP_ACCEPTED, ['Retry-After' => (string) $this->renditionDefinitionService->getRetryAfterInSeconds()]);
    }

    private function notFound(string $name): never
    {
        $this->renditionMetricsService->record($name, RenditionMetricsService::NOT_FOUND);

        throw $this->client404NotFoundExceptionFactory->createFromTemplate();
    }
}
