<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Controller\WebDav\CopyWebDavController;
use App\Controller\WebDav\MoveWebDavController;
use App\EventSystem\Etag\Event\FileEtagEvent;
use App\Exception\Client400BadContentException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client412PreconditionFailedException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client412PreconditionFailedExceptionFactory;
use App\Service\Lock\ElementLockService;
use App\Type\Lock\ElementLock;
use App\Type\Uuid;
use App\Type\WebDav\WebDavIfCondition;
use App\Type\WebDav\WebDavResolvedPath;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

use function Safe\preg_replace;

/**
 * Evaluates the header `If` of a WebDAV request (RFC 4918, section 10.4.3): the request goes on if one of its lists is
 * true, otherwise it is answered with 412. The lock tokens of the header are submitted either way, see LockTokenService.
 *
 * Locks belong to elements and stay with them when they are moved. Editors which move a locked file away and write a new
 * one to its path keep sending the token, so a token is also true for the URL path which was locked.
 *
 * Also more lenient than the RFC: clients send the token of a locked folder without tagging the list with its URL. So a
 * token of the parent folder counts, and, for a list without tag, one of the destination of `MOVE` and `COPY`.
 */
class WebDavIfHeaderEvaluator
{
    public function __construct(
        private WebDavIfHeaderParser $webDavIfHeaderParser,
        private WebDavPathService $webDavPathService,
        private ElementLockService $elementLockService,
        private EventDispatcherInterface $eventDispatcher,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client412PreconditionFailedExceptionFactory $client412PreconditionFailedExceptionFactory,
    ) {
    }

    /**
     * @throws Client400BadContentException
     * @throws Client412PreconditionFailedException
     */
    public function assertHolds(Request $request, WebDavResolvedPath $path, Uuid $userId): void
    {
        if (!$request->headers->has('If')) {
            return;
        }
        $lists = $this->webDavIfHeaderParser->parse(implode(' ', $request->headers->all('If')));
        if (null === $lists) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The header 'If' is malformed, see RFC 4918, section 10.4.");
        }
        /** @var array<string, array{?WebDavResolvedPath, string, ?list<string>}> $states */
        $states = [];
        foreach ($lists as $list) {
            $key = $list->resource ?? '';
            if (!array_key_exists($key, $states)) {
                $states[$key] = null === $list->resource
                    ? [$path, $this->getHref($path), null]
                    : $this->resolveResource($request, $list->resource, $userId);
            }
            [$resourcePath, $href] = $states[$key];
            foreach ($list->conditions as $condition) {
                if ($condition->isEntityTag) {
                    $holds = $this->matchesEntityTag($condition, $resourcePath);
                } else {
                    $states[$key][2] ??= null === $list->resource
                        ? [...$this->getLockTokens($resourcePath), ...$this->getDestinationLockTokens($request, $userId)]
                        : $this->getLockTokens($resourcePath);
                    $holds = in_array($condition->value, $states[$key][2], true)
                        || null !== $this->elementLockService->findLockByRoot($userId, $condition->value, $href);
                }
                if ($holds === $condition->isNegated) {
                    continue 2;
                }
            }

            return;
        }

        throw $this->client412PreconditionFailedExceptionFactory->createFromTemplate("None of the conditions of the header 'If' is true.");
    }

    /**
     * Resources which don't exist, can't be read or belong to another server have no state.
     *
     * @return array{?WebDavResolvedPath, string, null}
     */
    private function resolveResource(Request $request, string $url, Uuid $userId): array
    {
        /** @var string $path */
        $path = preg_replace('#^[a-z]+://[^/]*#i', '', $url);
        $prefix = $request->getBaseUrl().WebDavPathService::DEFAULT_URL_PREFIX.'/';
        if (!str_starts_with($path, $prefix)) {
            return [null, $path, null];
        }
        try {
            $resolved = $this->webDavPathService->resolvePath(substr($path, strlen($prefix)), $userId, true);
        } catch (Client400BadContentException|Client404NotFoundException) {
            return [null, $path, null];
        }

        return [$resolved, $this->getHref($resolved), null];
    }

    private function getHref(WebDavResolvedPath $path): string
    {
        return WebDavPathService::DEFAULT_URL_PREFIX.'/'.$path->getCanonicalPath();
    }

    /**
     * @return list<string>
     */
    private function getDestinationLockTokens(Request $request, Uuid $userId): array
    {
        $destination = $request->headers->get('Destination');
        if (null === $destination || !($request->isMethod(MoveWebDavController::METHOD) || $request->isMethod(CopyWebDavController::METHOD))) {
            return [];
        }

        return $this->getLockTokens($this->resolveResource($request, $destination, $userId)[0]);
    }

    /**
     * @return list<string> tokens of the locks which cover the resource, or its parent folder
     */
    private function getLockTokens(?WebDavResolvedPath $path): array
    {
        if (null === $path) {
            return [];
        }

        $locks = $this->elementLockService->getEffectiveLocks($path->getLastId());
        if (!$path->isNew() && null !== $path->getLastElement()) {
            $locks = [...$locks, ...$this->elementLockService->getLocks($path->getParentIdOfLastElement())];
        }

        return array_map(static fn (ElementLock $lock): string => $lock->token, $locks);
    }

    private function matchesEntityTag(WebDavIfCondition $condition, ?WebDavResolvedPath $path): bool
    {
        if (null === $path || $path->isNew() || $path->isCollection()) {
            return false;
        }
        $event = new FileEtagEvent($path->getLastId());
        $this->eventDispatcher->dispatch($event);
        $etag = $event->getEtag();

        // strong comparison: a weak entity tag never matches
        return null !== $etag && $condition->value === sprintf('"%s"', $etag->getEtag());
    }
}
