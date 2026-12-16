<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Lock\ElementLock;
use DateTimeInterface;

/**
 * One `response` of a PROPFIND answer: the live properties of an element as they are shown in the WebDAV tree.
 */
final readonly class WebDavResource
{
    /**
     * @param list<ElementLock> $locks             the active locks of the element
     * @param list<string>      $visibleLockTokens tokens of the locks which the user may see, tokens are secrets
     */
    public function __construct(
        public string $href,
        public bool $isCollection,
        public string $displayName,
        public ?DateTimeInterface $createdAt = null,
        public ?DateTimeInterface $lastModified = null,
        public ?int $contentLength = null,
        public ?string $contentType = null,
        public ?string $etag = null,
        public array $locks = [],
        public array $visibleLockTokens = [],
    ) {
    }
}
