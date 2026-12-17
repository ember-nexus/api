<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Type\AccessType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavListingEntry;
use App\Type\WebDav\WebDavNode;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use Symfony\Component\HttpFoundation\Request;

use function Safe\preg_match;

/**
 * Translates between request paths (`<root uuid>/<segment>/…`) and elements of the graph.
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
 */
class WebDavPathService
{
    /**
     * Default URL prefix of the WebDAV routes. It belongs to the routing only: internal paths, as used by this service,
     * start with the root uuid.
     */
    public const string DEFAULT_URL_PREFIX = '/webdav';

    /**
     * A single PROPFIND response is built in memory, so the number of children is limited.
     */
    public const int MAX_CHILDREN = 10000;

    public function __construct(
        private WebDavTreeRepositoryInterface $repository,
        private WebDavNameService $nameService,
        private AccessChecker $accessChecker,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
    ) {
    }

    /**
     * Resolves the path of the request, see resolvePath(). The URL prefix of the route is removed first; the raw, still
     * percent-encoded path is used, as every segment has to be decoded exactly once.
     *
     * @throws Client400BadContentException
     * @throws Client404NotFoundException
     */
    public function resolve(Request $request, Uuid $userId, bool $allowNewTarget = false, string $urlPrefix = self::DEFAULT_URL_PREFIX): WebDavResolvedPath
    {
        return $this->resolvePath($this->getInternalPath($request, $urlPrefix), $userId, $allowNewTarget);
    }

    /**
     * Whether the user may read the root element of the path of the request. Without it every path below it does not
     * exist for the user, which is a denial, while a missing element below a readable root is an ordinary 404.
     *
     * @throws Client400BadContentException
     */
    public function canReadRoot(Request $request, Uuid $userId, string $urlPrefix = self::DEFAULT_URL_PREFIX): bool
    {
        [$rootId] = $this->parsePath($this->getInternalPath($request, $urlPrefix));

        return $this->accessChecker->hasAccessToElement($userId, $rootId, AccessType::READ);
    }

    private function getInternalPath(Request $request, string $urlPrefix): string
    {
        // raw (still percent-encoded) path without base URL and query string, in contrast to the decoded one of the router
        $path = $request->getPathInfo();
        if (str_starts_with($path, $urlPrefix.'/')) {
            $path = substr($path, strlen($urlPrefix) + 1);
        }

        return $path;
    }

    /**
     * Resolves an internal path, `<root uuid>/<segment>/<segment>/…`, with percent-encoded segments. Missing and
     * inaccessible elements are answered identically.
     *
     * @param bool $allowNewTarget the last segment may be missing, it is then returned as the name of a new element
     *                             (PUT, MKCOL, destination of MOVE and COPY)
     *
     * @throws Client400BadContentException
     * @throws Client404NotFoundException
     */
    public function resolvePath(string $path, Uuid $userId, bool $allowNewTarget = false): WebDavResolvedPath
    {
        [$rootId, $segments, $hadTrailingSlash] = $this->parsePath($path);
        $this->assertCanBeRead($userId, $rootId);
        $root = $this->repository->getNode($rootId);
        if (null === $root) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        if ($root->hasFileType) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The root of a WebDAV path must be a collection, but the element is a file.');
        }

        /** @var list<WebDavPathElement> $elements */
        $elements = [];
        $pathIds = [$rootId->toString() => true];
        $parentId = $rootId;
        $parentIsCollection = true;
        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            $resolved = $parentIsCollection ? $this->resolveSegment($parentId, $segment, $pathIds, $userId) : null;
            if (null === $resolved) {
                if ($allowNewTarget && $index === $lastIndex && $parentIsCollection) {
                    return new WebDavResolvedPath($rootId, $elements, $segment, $hadTrailingSlash);
                }
                throw $this->client404NotFoundExceptionFactory->createFromTemplate();
            }
            [$node, $canonicalSegment] = $resolved;
            $elements[] = new WebDavPathElement($node->id, $node->getKind(), $canonicalSegment, $segment);
            $pathIds[$node->id->toString()] = true;
            $parentId = $node->id;
            $parentIsCollection = $node->getKind()->isCollection();
        }

        return new WebDavResolvedPath($rootId, $elements, null, $hadTrailingSlash);
    }

    /**
     * Lists the readable children of the last element of the path (PROPFIND, Depth 1).
     *
     * @return list<WebDavListingEntry>
     *
     * @throws Client400BadContentException
     * @throws Client403ForbiddenException
     * @throws Client404NotFoundException
     */
    public function listChildren(WebDavResolvedPath $path, Uuid $userId): array
    {
        if ($path->isNew()) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
        if (!$path->isCollection()) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('Only collections have children.');
        }
        // a listing is built in memory: reading one row more than allowed is enough to know that it is too large
        $rows = $this->repository->getChildren($path->getLastId(), self::MAX_CHILDREN + 1);
        if (count($rows) > self::MAX_CHILDREN) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf('The collection has more than %d children, which is more than PROPFIND lists.', self::MAX_CHILDREN));
        }
        $children = array_values(array_filter(
            $rows,
            static fn (WebDavNode $child): bool => $child->getKind()->isVisible()
        ));
        $segments = $this->nameService->generateSegments($children);
        $pathIds = array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $path->getIds()));
        $basePath = $path->getPath();
        // one bulk access check for all remaining children instead of one query per child
        $candidateIds = [];
        foreach ($children as $child) {
            if (isset($segments[$child->id->toString()]) && !isset($pathIds[$child->id->toString()])) {
                $candidateIds[] = $child->id;
            }
        }
        $readable = [];
        foreach ($this->accessChecker->checkUserAccessToMultipleElements($userId, $candidateIds) as $readableId) {
            $readable[$readableId->toString()] = true;
        }
        $entries = [];
        foreach ($children as $child) {
            $id = $child->id->toString();
            if (!isset($readable[$id])) {
                continue;
            }
            $kind = $child->getKind();
            $entries[] = new WebDavListingEntry(
                $basePath.rawurlencode($segments[$id]).($kind->isCollection() ? '/' : ''),
                $segments[$id],
                $child,
                $kind
            );
        }

        return $entries;
    }

    /**
     * @param array<string, true> $pathIds base62 ids which are already part of the path
     *
     * @return array{0: WebDavNode, 1: string}|null the element and its canonical (generated) segment, which may differ
     *                                              from the requested one if an older or alternative form was used
     */
    private function resolveSegment(Uuid $parentId, string $segment, array $pathIds, Uuid $userId): ?array
    {
        $suffixed = $this->nameService->parseSuffixedSegment($segment);
        $names = [$segment];
        if (null !== $suffixed) {
            $names[] = $suffixed['name'];
        }
        $tails = array_values(array_filter(
            $names,
            static fn (string $name): bool => WebDavNameService::FRAGMENT_LENGTH === strlen($name)
        ));
        /** @var list<WebDavNode> $candidates */
        $candidates = array_values(array_filter(
            $this->repository->findChildren($parentId, array_values(array_unique($names)), $tails),
            static fn (WebDavNode $child): bool => $child->getKind()->isVisible()
        ));

        $generated = $this->nameService->generateSegments($candidates);
        $match = $this->findExactMatch($candidates, $generated, $segment) ?? $this->findSuffixMatch($candidates, $suffixed);
        if (null === $match || isset($pathIds[$match->id->toString()])) {
            return null;
        }
        if (!$this->accessChecker->hasAccessToElement($userId, $match->id, AccessType::READ)) {
            return null;
        }

        return [$match, $generated[$match->id->toString()] ?? $segment];
    }

    /**
     * @param list<WebDavNode>      $candidates
     * @param array<string, string> $generated
     */
    private function findExactMatch(array $candidates, array $generated, string $segment): ?WebDavNode
    {
        foreach ($candidates as $candidate) {
            if (($generated[$candidate->id->toString()] ?? null) === $segment) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<WebDavNode>                                       $candidates
     * @param array{name: string, fragment: string, full: bool}|null $suffixed
     */
    private function findSuffixMatch(array $candidates, ?array $suffixed): ?WebDavNode
    {
        if (null === $suffixed) {
            return null;
        }
        $matches = array_values(array_filter(
            $candidates,
            function (WebDavNode $candidate) use ($suffixed): bool {
                if ($this->nameService->getDisplayName($candidate) !== $suffixed['name']) {
                    return false;
                }
                $id = $candidate->id->toString();

                return $suffixed['full'] ? $id === $suffixed['fragment'] : str_ends_with($id, $suffixed['fragment']);
            }
        ));

        return 1 === count($matches) ? $matches[0] : null;
    }

    private function assertCanBeRead(Uuid $userId, Uuid $elementId): void
    {
        if (!$this->accessChecker->hasAccessToElement($userId, $elementId, AccessType::READ)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }
    }

    /**
     * @return array{0: Uuid, 1: list<string>, 2: bool} root id, the validated, normalized segments and whether the path ended with a slash
     */
    private function parsePath(string $path): array
    {
        $parts = explode('/', str_starts_with($path, '/') ? substr($path, 1) : $path);
        $rawRoot = array_shift($parts);
        $hadTrailingSlash = true; // `/webdav/<root>` has no slash after the root, but is handled below
        if ([] !== $parts && '' === $parts[array_key_last($parts)]) {
            array_pop($parts); // a single trailing slash is accepted
        } else {
            $hadTrailingSlash = false;
        }
        if (1 !== preg_match('/^[0-9A-Za-z]{37}$/', $rawRoot) || !Uuid::isValid($rawRoot)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The root of the path is not a valid base62 UUID.');
        }

        $segments = [];
        foreach ($parts as $part) {
            $segments[] = $this->parseSegment($part);
        }

        return [Uuid::fromBase62Sort($rawRoot), $segments, $hadTrailingSlash];
    }

    private function parseSegment(string $rawSegment): string
    {
        // decoded exactly once; an encoded slash only shows up as a character inside of the segment
        $segment = $this->nameService->normalize(rawurldecode($rawSegment));
        if (null === $segment) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The path contains a segment which is not valid UTF-8.');
        }
        if (!$this->nameService->isValidSegment($segment)) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The path contains an empty segment, a dot segment or forbidden characters.');
        }

        return $segment;
    }
}
