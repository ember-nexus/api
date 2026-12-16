<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;
use InvalidArgumentException;

/**
 * What a `COPY` has to write, in a form which can be queued.
 */
final readonly class WebDavCopyJob
{
    /**
     * @param Uuid                           $parentId        folder which receives the copy
     * @param string                         $segment         last segment of the destination path
     * @param Uuid|null                      $replacedId      file whose content is replaced; nothing is created then
     * @param non-empty-list<WebDavCopyItem> $items           the copied element first, parents before their children
     * @param bool                           $rootFilePending whether the request created the copied element without its
     *                                                        file, which is too large to be copied within the request
     * @param list<string>                   $lockTokenHashes hashes of the lock tokens which the request submitted
     */
    public function __construct(
        public Uuid $userId,
        public Uuid $parentId,
        public string $segment,
        public ?Uuid $replacedId,
        public array $items,
        public bool $rootFilePending = false,
        public array $lockTokenHashes = [],
    ) {
    }

    public static function hashLockToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array<string, mixed>
     */
    public function toMessage(): array
    {
        return [
            'userId' => $this->userId->toString(),
            'parentId' => $this->parentId->toString(),
            'segment' => $this->segment,
            'rootFilePending' => $this->rootFilePending,
            'lockTokenHashes' => $this->lockTokenHashes,
            'replacedId' => $this->replacedId?->toString(),
            'items' => array_map(
                static fn (WebDavCopyItem $item): array => [$item->sourceId->toString(), $item->copyId->toString(), $item->implicit, $item->collection, $item->links],
                $this->items
            ),
        ];
    }

    /**
     * @param array<string, mixed> $message
     */
    public static function fromMessage(array $message): self
    {
        $userId = $message['userId'] ?? null;
        $parentId = $message['parentId'] ?? null;
        $segment = $message['segment'] ?? null;
        /** @var string|null $replacedId */
        $replacedId = $message['replacedId'] ?? null;
        /** @var list<array{string, string, bool, bool, list<array{int, int}>}>|null $rawItems */
        $rawItems = $message['items'] ?? null;
        if (!is_string($userId) || !is_string($parentId) || !is_string($segment) || null === $rawItems || [] === $rawItems) {
            throw new InvalidArgumentException("Expected queue message to contain 'userId', 'parentId', 'segment' and 'items'.");
        }
        /** @var list<string> $lockTokenHashes */
        $lockTokenHashes = $message['lockTokenHashes'] ?? [];
        $items = [];
        foreach ($rawItems as $rawItem) {
            [$sourceId, $copyId, $implicit, $collection, $links] = $rawItem;
            $items[] = new WebDavCopyItem(Uuid::fromString($sourceId), Uuid::fromString($copyId), $implicit, $collection, $links);
        }

        return new self(
            Uuid::fromString($userId),
            Uuid::fromString($parentId),
            $segment,
            null === $replacedId ? null : Uuid::fromString($replacedId),
            $items,
            true === ($message['rootFilePending'] ?? false),
            $lockTokenHashes
        );
    }
}
