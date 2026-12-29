<?php

declare(strict_types=1);

namespace App\Service\Lock;

use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementRequestLockService;
use App\Type\Lock\ElementLock;
use App\Type\Lock\LockScope;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Predis\ClientContextInterface;
use Tuupola\Base58;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Stores the locks which clients took on elements (WebDAV `LOCK`). Locks live in Redis: one hash per element, which maps
 * the lock token to the lock, and expire on their own. They are lost if Redis is flushed, which releases them.
 *
 * Changes are serialized with the request lock of the element, so that two requests can't both take an exclusive lock.
 * New locks are serialized globally on top, as a lock of depth infinity conflicts with locks of other elements.
 *
 * The ids of locked elements are indexed in a hash, whose fields expire with the locks (Redis 7.4), and so is the
 * element of every token. Without locks of depth infinity, checking a write costs one Redis command on top of reading
 * the locks of the element; with them, the ancestors of the element are looked up in the index, whatever its size.
 */
class ElementLockService
{
    public const int MAX_TIMEOUT_IN_SECONDS = 3600;
    public const int DEFAULT_TIMEOUT_IN_SECONDS = 3600;
    public const int MAX_OWNER_LENGTH = 1024;
    private const int CREATION_LOCK_IN_MILLISECONDS = 10000;
    private const int LOOKUP_BATCH_SIZE = 1000;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private ElementRequestLockService $elementRequestLockService,
        private ElementLockTreeService $elementLockTreeService,
    ) {
    }

    /**
     * @return list<ElementLock> the active locks of the element
     */
    public function getLocks(Uuid $elementId): array
    {
        $key = (string) $this->redisKeyFactory->getElementLockRedisKey($elementId);

        /** @var array<string, string> $entries */
        $entries = $this->redisClient->hgetall($key);

        return $this->parseEntries($key, $entries, $elementId);
    }

    /**
     * @return list<ElementLock> the locks which protect the element: its own ones and those of depth infinity of its
     *                           ancestors
     */
    public function getEffectiveLocks(Uuid $elementId): array
    {
        return [...$this->getLocks($elementId), ...$this->getInheritedLocks($elementId)];
    }

    /**
     * @return list<ElementLock> the locks of depth infinity of the ancestors of the element
     */
    public function getInheritedLocks(Uuid $elementId): array
    {
        if (!$this->hasIndexedElements(true)) {
            return [];
        }
        $locks = $this->getIndexedLocks($this->elementLockTreeService->getAncestorIds($elementId), true);

        return array_merge(...array_values($locks));
    }

    /**
     * Like getEffectiveLocks() for many elements at once.
     *
     * @param list<Uuid> $elementIds
     *
     * @return array<string, true> ids of the elements which are locked
     */
    public function getLockedIds(array $elementIds): array
    {
        $locked = array_fill_keys(array_keys($this->getLocksMany($elementIds)), true);
        if (!$this->hasIndexedElements(true)) {
            return $locked;
        }

        return $locked + $this->filterByLocks($this->elementLockTreeService->getAncestorIdsMany($elementIds), true);
    }

    /**
     * Like getDescendantLocks() for many elements at once.
     *
     * @param list<Uuid> $elementIds
     *
     * @return array<string, true> ids of the elements which have a locked element below them
     */
    public function getIdsWithLockedDescendants(array $elementIds): array
    {
        $indexKey = (string) $this->redisKeyFactory->getElementLockIndexRedisKey(false);
        $size = $this->redisClient->hlen($indexKey);
        if (0 === $size) {
            return [];
        }
        $candidates = null;
        if ($size <= self::LOOKUP_BATCH_SIZE) {
            /** @var list<string> $candidates */
            $candidates = $this->redisClient->hkeys($indexKey);
        }

        return $this->filterByLocks($this->elementLockTreeService->getDescendantIdsMany($elementIds, $candidates), false);
    }

    /**
     * @param array<string, list<string>> $otherIdsById
     *
     * @return array<string, true> ids for which at least one of the other elements is locked
     */
    private function filterByLocks(array $otherIdsById, bool $onlyInfinite): array
    {
        if ([] === $otherIdsById) {
            return [];
        }
        $locks = $this->getIndexedLocks(array_values(array_unique(array_merge(...array_values($otherIdsById)))), $onlyInfinite);

        $matches = array_filter($otherIdsById, static fn (array $otherIds): bool => [] !== array_intersect_key($locks, array_flip($otherIds)));

        return array_fill_keys(array_keys($matches), true);
    }

    /**
     * Whether any element is locked at all, so that bulk writes can skip the per element checks if there is none.
     */
    public function hasAnyLocks(): bool
    {
        return $this->hasIndexedElements(false);
    }

    /**
     * @return array<string, list<ElementLock>> the locks of depth infinity which the children of an element get through
     *                                          their other owners, by child id
     */
    public function getLocksOfOtherOwners(Uuid $parentId): array
    {
        if (!$this->hasIndexedElements(true)) {
            return [];
        }
        $ancestorsByChild = $this->elementLockTreeService->getOtherAncestorIdsOfChildren($parentId);
        $locks = $this->getIndexedLocks(array_values(array_unique(array_merge(...array_values($ancestorsByChild)))), true);
        $locksByChild = [];
        foreach ($ancestorsByChild as $childId => $ancestorIds) {
            $inherited = array_merge(...array_values(array_intersect_key($locks, array_flip($ancestorIds))));
            if ([] !== $inherited) {
                $locksByChild[$childId] = $inherited;
            }
        }

        return $locksByChild;
    }

    /**
     * @return array<string, list<ElementLock>> locks of the elements below the element, by element id
     */
    public function getDescendantLocks(Uuid $elementId): array
    {
        $indexKey = (string) $this->redisKeyFactory->getElementLockIndexRedisKey(false);
        $size = $this->redisClient->hlen($indexKey);
        if (0 === $size) {
            return [];
        }
        $candidates = null;
        if ($size <= self::LOOKUP_BATCH_SIZE) {
            /** @var list<string> $candidates */
            $candidates = $this->redisClient->hkeys($indexKey);
        }

        return $this->getIndexedLocks($this->elementLockTreeService->getDescendantIds($elementId, $candidates), false);
    }

    /**
     * @return ElementLock|null the lock of the user with this token which was taken on this URL path, whatever element
     *                          is behind it now
     */
    public function findLockByRoot(Uuid $userId, string $token, string $root): ?ElementLock
    {
        $elementId = $this->redisClient->get((string) $this->redisKeyFactory->getElementLockTokenRedisKey($token));
        if (null === $elementId) {
            return null;
        }
        foreach ($this->getLocks(Uuid::fromString($elementId)) as $lock) {
            if ($lock->token === $token && $lock->userId->toString() === $userId->toString() && null !== $lock->root && rtrim($lock->root, '/') === rtrim($root, '/')) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * @param list<Uuid> $elementIds
     *
     * @return array<string, list<ElementLock>> active locks by element id, elements without locks are left out
     */
    public function getLocksMany(array $elementIds): array
    {
        if ([] === $elementIds) {
            return [];
        }
        $keys = array_map(fn (Uuid $id): string => (string) $this->redisKeyFactory->getElementLockRedisKey($id), $elementIds);
        /** @var list<array<string, string>> $results */
        $results = $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->hgetall($key);
            }
        });
        $locks = [];
        foreach ($elementIds as $index => $elementId) {
            $active = $this->parseEntries($keys[$index], $results[$index], $elementId);
            if ([] !== $active) {
                $locks[$elementId->toString()] = $active;
            }
        }

        return $locks;
    }

    /**
     * Takes a lock, unless it conflicts with an existing one: an exclusive lock needs an element without locks, a
     * shared lock one without exclusive lock. This covers inherited locks, and for depth infinity those below.
     *
     * @return ElementLock|null null if the lock conflicts with an existing lock
     */
    public function create(Uuid $elementId, Uuid $userId, LockScope $scope, ?string $owner, int $timeoutInSeconds, bool $infinite = false, ?string $root = null): ?ElementLock
    {
        $timeoutInSeconds = $this->clampTimeout($timeoutInSeconds);
        $creationKey = (string) $this->redisKeyFactory->getElementLockCreationRedisKey();
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            if (null !== $this->redisClient->set($creationKey, '1', 'PX', self::CREATION_LOCK_IN_MILLISECONDS, 'NX')) {
                break;
            }
            usleep(20000);
        }
        if (50 === $attempt) {
            return null;
        }
        try {
            return $this->whileLocked($elementId, function () use ($elementId, $userId, $scope, $owner, $timeoutInSeconds, $infinite, $root): ?ElementLock {
                $existingLocks = $this->getEffectiveLocks($elementId);
                if ($infinite) {
                    foreach ($this->getDescendantLocks($elementId) as $locks) {
                        $existingLocks = [...$existingLocks, ...$locks];
                    }
                }
                foreach ($existingLocks as $existing) {
                    if (LockScope::EXCLUSIVE === $scope || LockScope::EXCLUSIVE === $existing->scope) {
                        return null;
                    }
                }
                $lock = new ElementLock(
                    ElementLock::TOKEN_PREFIX.self::generateTokenValue(),
                    $userId,
                    $scope,
                    null === $owner ? null : mb_substr($owner, 0, self::MAX_OWNER_LENGTH),
                    $timeoutInSeconds,
                    time() + $timeoutInSeconds,
                    $infinite,
                    $root,
                    $elementId,
                );
                $this->store($elementId, $lock);

                return $lock;
            });
        } finally {
            $this->redisClient->del([$creationKey]);
        }
    }

    /**
     * Sets the new timeout of a lock, counted from now.
     *
     * @return ElementLock|null null if the lock does not exist (anymore)
     */
    public function refresh(Uuid $elementId, string $token, int $timeoutInSeconds): ?ElementLock
    {
        $timeoutInSeconds = $this->clampTimeout($timeoutInSeconds);

        return $this->whileLocked($elementId, function () use ($elementId, $token, $timeoutInSeconds): ?ElementLock {
            foreach ($this->getLocks($elementId) as $lock) {
                if ($lock->token === $token) {
                    $refreshed = $lock->withExpiration($timeoutInSeconds, time() + $timeoutInSeconds);
                    $this->store($elementId, $refreshed);

                    return $refreshed;
                }
            }

            return null;
        });
    }

    public function remove(Uuid $elementId, string $token): void
    {
        $this->whileLocked($elementId, function () use ($elementId, $token): void {
            $this->redisClient->hdel((string) $this->redisKeyFactory->getElementLockRedisKey($elementId), [$token]);
            $this->redisClient->del([(string) $this->redisKeyFactory->getElementLockTokenRedisKey($token)]);
            $locks = $this->getLocks($elementId);
            if ([] === $locks) {
                $this->removeFromIndex($elementId, false);
            }
            if ([] === array_filter($locks, static fn (ElementLock $lock): bool => $lock->infinite)) {
                $this->removeFromIndex($elementId, true);
            }
        });
    }

    /**
     * For deleted elements. The keys of their tokens expire on their own.
     */
    public function removeAll(Uuid $elementId): void
    {
        $this->redisClient->del([(string) $this->redisKeyFactory->getElementLockRedisKey($elementId)]);
        $this->removeFromIndex($elementId, false);
        $this->removeFromIndex($elementId, true);
    }

    public function clampTimeout(int $timeoutInSeconds): int
    {
        return max(1, min(self::MAX_TIMEOUT_IN_SECONDS, $timeoutInSeconds));
    }

    /**
     * The random part of a lock token, in the format of the secret of user tokens, see TokenGenerator.
     */
    private static function generateTokenValue(): string
    {
        return (new Base58())->encode(random_bytes(16));
    }

    private function store(Uuid $elementId, ElementLock $lock): void
    {
        $key = (string) $this->redisKeyFactory->getElementLockRedisKey($elementId);
        $this->redisClient->hset($key, $lock->token, json_encode($lock->toArray()));
        // fields expire one by one, the hash disappears with its last field
        $this->redisClient->hexpire($key, $lock->timeoutInSeconds, [$lock->token]);
        $this->redisClient->set((string) $this->redisKeyFactory->getElementLockTokenRedisKey($lock->token), $elementId->toString(), 'EX', $lock->timeoutInSeconds);
        foreach ($lock->infinite ? [false, true] : [false] as $onlyInfinite) {
            $indexKey = (string) $this->redisKeyFactory->getElementLockIndexRedisKey($onlyInfinite);
            $field = $elementId->toString();
            // HSET on an existing field would clear its expiration, HSETNX leaves it alone
            $this->redisClient->hsetnx($indexKey, $field, '1');
            // the entry lives as long as the longest lock of the element: set it, then only ever extend it
            $this->redisClient->hexpire($indexKey, $lock->timeoutInSeconds, [$field], 'NX');
            $this->redisClient->hexpire($indexKey, $lock->timeoutInSeconds, [$field], 'GT');
        }
    }

    private function hasIndexedElements(bool $onlyInfinite): bool
    {
        return $this->redisClient->hlen((string) $this->redisKeyFactory->getElementLockIndexRedisKey($onlyInfinite)) > 0;
    }

    private function removeFromIndex(Uuid $elementId, bool $onlyInfinite): void
    {
        $this->redisClient->hdel((string) $this->redisKeyFactory->getElementLockIndexRedisKey($onlyInfinite), [$elementId->toString()]);
    }

    /**
     * @param list<string> $elementIds
     *
     * @return array<string, list<ElementLock>> active locks of those of the elements which are in the index, by element id
     */
    private function getIndexedLocks(array $elementIds, bool $onlyInfinite): array
    {
        $indexKey = (string) $this->redisKeyFactory->getElementLockIndexRedisKey($onlyInfinite);
        $indexed = [];
        foreach (array_chunk($elementIds, self::LOOKUP_BATCH_SIZE) as $batch) {
            /** @var list<string|null> $values */
            $values = $this->redisClient->hmget($indexKey, $batch);
            foreach ($batch as $position => $elementId) {
                if (null !== ($values[$position] ?? null)) {
                    $indexed[] = Uuid::fromString($elementId);
                }
            }
        }
        $locks = $this->getLocksMany($indexed);
        if ($onlyInfinite) {
            $locks = array_filter(array_map(
                static fn (array $elementLocks): array => array_values(array_filter($elementLocks, static fn (ElementLock $lock): bool => $lock->infinite)),
                $locks
            ));
        }

        return $locks;
    }

    /**
     * @param array<string, string> $entries
     *
     * @return list<ElementLock>
     *
     * @psalm-suppress MixedAssignment
     */
    private function parseEntries(string $key, array $entries, Uuid $elementId): array
    {
        $now = time();
        $locks = [];
        foreach ($entries as $token => $json) {
            $data = json_decode($json, true);
            $lock = is_array($data) ? ElementLock::tryFromArray($data, $elementId) : null;
            if (null === $lock || $lock->isExpired($now)) {
                $this->redisClient->hdel($key, [$token]);
                continue;
            }
            $locks[] = $lock;
        }
        usort($locks, static fn (ElementLock $a, ElementLock $b): int => $a->expiresAt <=> $b->expiresAt ?: strcmp($a->token, $b->token));

        return $locks;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T|null null if the element stayed busy
     */
    private function whileLocked(Uuid $elementId, callable $callback): mixed
    {
        // the request lock is held for at most a few milliseconds here; a busy element is not a conflict for the client
        $requestLock = null;
        for ($attempt = 0; $attempt < 50 && null === $requestLock; ++$attempt) {
            $requestLock = $this->elementRequestLockService->acquire($elementId);
            if (null === $requestLock) {
                usleep(20000);
            }
        }
        if (null === $requestLock) {
            return null;
        }
        try {
            return $callback();
        } finally {
            $this->elementRequestLockService->release($elementId, $requestLock);
        }
    }
}
