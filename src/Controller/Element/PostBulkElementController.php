<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointCorsHeaders;
use App\Attribute\EndpointSupportsIdempotencyKey;
use App\Service\Bulk\BulkRequestService;
use App\Type\Response\NdjsonResponse;
use App\Type\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;

/**
 * The bulk mode of `POST /` and `POST /<id>`. It has no routes of its own, requests with an NDJSON body are handed over
 * to it, see BulkContentTypeControllerEventListener.
 */
class PostBulkElementController extends AbstractController
{
    public function __construct(
        private BulkRequestService $bulkRequestService,
    ) {
    }

    #[EndpointCorsHeaders(requestHeaders: ['Prefer'], exposedHeaders: ['Preference-Applied'])]
    #[EndpointSupportsIdempotencyKey]
    public function postBulk(Request $request): NdjsonResponse
    {
        // only set on `POST /<id>`
        $parentId = $request->attributes->has('id') ? Uuid::fromString($request->attributes->getString('id')) : null;

        return $this->bulkRequestService->handle($request, $parentId);
    }
}
