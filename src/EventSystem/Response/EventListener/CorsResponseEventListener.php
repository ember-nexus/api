<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Service\CorsService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

use function in_array;

/**
 * Adds the CORS headers to every response, including error responses and preflight responses. Responses which are
 * created by the web server instead of the application carry `*` instead, see the Caddyfile.
 *
 * `Access-Control-Allow-Methods` is narrowed down in CorsAllowMethodsResponseEventListener.
 */
class CorsResponseEventListener
{
    // a header of responses, not of requests
    private const string CHALLENGE_RESPONSE_HEADER = 'WWW-Authenticate';

    public function __construct(
        private CorsService $corsService,
    ) {
    }

    #[AsEventListener]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $headers = $response->headers;

        $allowOrigin = $this->corsService->getAllowOrigin($request->headers->get('Origin'));
        if (null !== $allowOrigin) {
            // PHP refuses header values with line breaks, so the value of a request cannot add headers
            /** @psalm-suppress TaintedHeader */
            $headers->set('Access-Control-Allow-Origin', $allowOrigin);
        }
        if ('*' !== $allowOrigin) {
            // the answer depends on the origin, caches must not serve it to other origins
            $response->setVary('Origin', false);
        }

        $controller = $request->attributes->getString('_controller');
        $controller = '' === $controller ? null : $controller;
        $headers->set('Access-Control-Allow-Headers', implode(', ', $this->corsService->getAllowedRequestHeaders($controller)));
        $exposedHeaders = $this->corsService->getExposedHeaders($controller);
        if ($headers->has(self::CHALLENGE_RESPONSE_HEADER) && !in_array(self::CHALLENGE_RESPONSE_HEADER, $exposedHeaders, true)) {
            // the challenge of the WebDAV endpoints, which scripts of browsers may read as well
            $exposedHeaders[] = self::CHALLENGE_RESPONSE_HEADER;
        }
        if ([] !== $exposedHeaders) {
            $headers->set('Access-Control-Expose-Headers', implode(', ', $exposedHeaders));
        }
        if ($request->isMethod(Request::METHOD_OPTIONS)) {
            $headers->set('Access-Control-Max-Age', (string) CorsService::PREFLIGHT_MAX_AGE_IN_SECONDS);
        }
    }
}
