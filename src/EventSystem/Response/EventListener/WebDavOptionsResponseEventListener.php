<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Service\WebDav\WebDavPathService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * WebDAV clients ask `OPTIONS` whether a URL is a WebDAV resource: `DAV: 1, 2` announces the basic methods of class 1
 * and locking (class 2). The `Allow` header lists the methods, see AllowHeaderResponseEventListener.
 */
class WebDavOptionsResponseEventListener
{
    public const string COMPLIANCE_CLASSES = '1, 2';

    #[AsEventListener]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod(Request::METHOD_OPTIONS)) {
            return;
        }
        $path = $request->getPathInfo();
        $prefix = WebDavPathService::DEFAULT_URL_PREFIX;
        if ($prefix !== $path && !str_starts_with($path, $prefix.'/')) {
            return;
        }
        $event->getResponse()->headers->set('DAV', self::COMPLIANCE_CLASSES);
    }
}
