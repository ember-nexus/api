<?php

declare(strict_types=1);

namespace App\EventSystem\Response\EventListener;

use App\Service\WebDav\WebDavPathService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Several listeners add their own value to `Vary` (`Origin`, `Authorization`, `Prefer`), which results in one header
 * line per value. This listener runs after all of them and merges the values into a single line with comma separated,
 * deduplicated values in the order in which they were added, e.g. `Vary: Origin, Authorization, Prefer, Accept-Encoding`.
 *
 * `Accept-Encoding` is added to the line because the compression of the web server (`encode` in the Caddyfile) depends
 * on it. The web server only adds its own `Vary: Accept-Encoding` line if no line contains the value yet, which would
 * otherwise result in a second line. WebDAV responses are never compressed (the Caddyfile excludes `/webdav/*`), so
 * they don't vary by it and it is not added to them.
 */
class CompactVaryResponseEventListener
{
    #[AsEventListener(priority: -100)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $lines = $headers->all('Vary');
        if ([] === $lines) {
            return;
        }
        $values = [];
        foreach ($lines as $line) {
            foreach (explode(',', (string) $line) as $value) {
                $value = trim($value);
                if ('' === $value) {
                    continue;
                }
                $key = strtolower($value);
                if ('*' === $value) {
                    $values = ['*' => '*'];
                    break 2;
                }
                $values[$key] ??= $value;
            }
        }
        if ([] === $values) {
            $headers->remove('Vary');

            return;
        }
        if (!isset($values['*']) && !$this->isWebDavPath($event->getRequest()->getPathInfo())) {
            $values['accept-encoding'] ??= 'Accept-Encoding';
        }
        $headers->set('Vary', implode(', ', array_values($values)));
    }

    private function isWebDavPath(string $path): bool
    {
        $prefix = WebDavPathService::DEFAULT_URL_PREFIX;

        return $prefix === $path || str_starts_with($path, $prefix.'/');
    }
}
