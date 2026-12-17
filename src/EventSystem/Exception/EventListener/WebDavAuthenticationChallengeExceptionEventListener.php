<?php

declare(strict_types=1);

namespace App\EventSystem\Exception\EventListener;

use App\Exception\ProblemJsonException;
use App\Factory\Exception\Client401UnauthorizedExceptionFactory;
use App\Security\AuthProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

use function str_starts_with;

/**
 * Most WebDAV clients (Finder, Windows, davfs2, gio, KIO, ...) only send credentials after they were challenged with
 * `401` and `WWW-Authenticate`. Therefore on the WebDAV endpoints:
 *
 * - every `401` carries the challenge for basic authentication, the token is the password, see AuthorizationHeaderParser
 * - an anonymous user which is denied with `403` gets a `401` with the challenge instead, so that the client asks for
 *   credentials; a `404` is only turned into a `401` if the root of the path can't be read, see
 *   WebDavPathControllerEventListener. Anonymous users which can read the root get ordinary `404`s: clients rely on
 *   them to learn that a file does not exist yet. This reveals nothing, the answer is the same for elements which exist
 *   and which do not.
 *
 * Other endpoints are not challenged: a browser would open its own login dialog for every `401` of a script.
 */
class WebDavAuthenticationChallengeExceptionEventListener
{
    public const string CHALLENGE = 'Basic realm="Ember Nexus API", charset="UTF-8"';

    public function __construct(
        private AuthProvider $authProvider,
        private Client401UnauthorizedExceptionFactory $client401UnauthorizedExceptionFactory,
    ) {
    }

    // runs after the listeners which convert framework exceptions (priority 2048), before the one which creates the response
    #[AsEventListener(priority: 100)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$this->isWebDavRequest($event->getRequest())) {
            return;
        }
        $throwable = $event->getThrowable();
        if (!($throwable instanceof ProblemJsonException)) {
            return;
        }

        $status = $throwable->getStatus();
        if (401 === $status) {
            $unauthorized = $throwable;
        } elseif ($this->authProvider->isAnonymous() && 403 === $status) {
            $unauthorized = $this->client401UnauthorizedExceptionFactory->createFromTemplate();
        } else {
            return;
        }

        $event->setThrowable($unauthorized->setHeaders([
            ...$unauthorized->getHeaders(),
            'WWW-Authenticate' => self::CHALLENGE,
        ]));
    }

    private function isWebDavRequest(Request $request): bool
    {
        $path = $request->getPathInfo();

        return '/webdav' === $path || str_starts_with($path, '/webdav/');
    }
}
