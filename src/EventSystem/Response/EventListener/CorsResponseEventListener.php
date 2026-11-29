<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Service\CorsService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Adds the CORS headers to every response, including error responses and preflight responses. Responses which are
 * created by the web server instead of the application carry `*` instead, see the Caddyfile.
 *
 * `Access-Control-Allow-Methods` is narrowed down in CorsAllowMethodsResponseEventListener.
 */
class CorsResponseEventListener
{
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
        if ([] !== $exposedHeaders) {
            $headers->set('Access-Control-Expose-Headers', implode(', ', $exposedHeaders));
        }
        if ($request->isMethod(Request::METHOD_OPTIONS)) {
            $headers->set('Access-Control-Max-Age', (string) CorsService::PREFLIGHT_MAX_AGE_IN_SECONDS);
        }
    }
}
