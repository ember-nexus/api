<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Attribute\EndpointWithoutAuthentication;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * What a URL answers depends on the token: the same path is a 200, a 404 (the element is not readable for the token,
 * which hides that it exists) or a 401. Therefore every response carries `Vary: Authorization`, errors included, except
 * those of endpoints which do not look at the token ({@see EndpointWithoutAuthentication}) and the answers to `OPTIONS`,
 * which are given before any token is read.
 *
 * All responses are `Cache-Control: no-cache, private` or `no-store, private`, so compliant caches neither store them
 * nor reuse them without asking the server. `Vary` keeps the answers for different tokens apart in caches which are
 * too lenient, and makes the dependency visible. Responses of `PROPFIND`, `PROPPATCH`, `MKCOL`, `PUT` and `DELETE` are
 * not cached anyway, the header is sent for consistency.
 */
class VaryAuthorizationEventListener
{
    public const string ATTRIBUTE_INDEPENDENT_OF_TOKEN = '_independent_of_token';

    #[AsEventListener]
    public function onKernelController(ControllerEvent $event): void
    {
        if (count($event->getAttributes(EndpointWithoutAuthentication::class)) > 0) {
            $event->getRequest()->attributes->set(self::ATTRIBUTE_INDEPENDENT_OF_TOKEN, true);
        }
    }

    #[AsEventListener]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethod(Request::METHOD_OPTIONS) || $request->attributes->getBoolean(self::ATTRIBUTE_INDEPENDENT_OF_TOKEN)) {
            return;
        }
        $event->getResponse()->setVary('Authorization', false);
    }
}
