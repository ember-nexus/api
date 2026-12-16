<?php

declare(strict_types=1);

namespace App\EventSystem\Request\EventListener;

use App\Service\WebDav\WebDavPathService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * Answers CORS preflight requests (`OPTIONS`) with an empty response. Below `/webdav`, only requests with the header
 * `Access-Control-Request-Method` are preflight requests, all others are WebDAV requests, see OptionsWebDavController.
 *
 * The route of the requested method
 * (`Access-Control-Request-Method`) is resolved here, as it has no route of its own, so that the response listeners
 * can narrow `Allow` and the CORS headers down to what the endpoint really supports, see CorsResponseEventListener.
 *
 * Needs a higher priority than the router listener (32), which would answer with 405.
 */
class CorsPreflightRequestEventListener
{
    public function __construct(
        private RouterInterface $router,
    ) {
    }

    #[AsEventListener(priority: 64)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod(Request::METHOD_OPTIONS)) {
            return;
        }
        $requestedMethod = $request->headers->get('Access-Control-Request-Method');
        if (null === $requestedMethod && $this->isWebDavPath($request->getPathInfo())) {
            return;
        }
        $requestedMethod = strtoupper($requestedMethod ?? 'GET');
        $context = $this->router->getContext();
        $originalMethod = $context->getMethod();
        $context->setMethod($requestedMethod);
        try {
            /** @var array<string, mixed> $matchedRoute */
            $matchedRoute = array_filter($this->router->match($request->getPathInfo()), is_string(...), ARRAY_FILTER_USE_KEY);
            $request->attributes->add($matchedRoute);
        } catch (RoutingException) {
            // unknown URL or method, answered with the headers of every endpoint
        } finally {
            $context->setMethod($originalMethod);
        }
        $event->setResponse(new Response('', Response::HTTP_NO_CONTENT));
    }

    private function isWebDavPath(string $path): bool
    {
        return WebDavPathService::DEFAULT_URL_PREFIX === $path || str_starts_with($path, WebDavPathService::DEFAULT_URL_PREFIX.'/');
    }
}
