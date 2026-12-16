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
 */
class ElementLockService
{
    public const int MAX_TIMEOUT_IN_SECONDS = 3600;
    public const int DEFAULT_TIMEOUT_IN_SECONDS = 3600;
    public const int MAX_OWNER_LENGTH = 1024;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private ElementRequestLockService $elementRequestLockService,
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

        return $this->parseEntries($key, $entries);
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
            $active = $this->parseEntries($keys[$index], $results[$index]);
            if ([] !== $active) {
                $locks[$elementId->toString()] = $active;
            }
        }

        return $locks;
    }

    /**
     * Takes a lock, unless it conflicts with an existing one: an exclusive lock needs an element without locks, a
     * shared lock one without exclusive lock.
     *
     * @return ElementLock|null null if the lock conflicts with an existing lock
     */
    public function create(Uuid $elementId, Uuid $userId, LockScope $scope, ?string $owner, int $timeoutInSeconds): ?ElementLock
    {
        $timeoutInSeconds = $this->clampTimeout($timeoutInSeconds);

        return $this->whileLocked($elementId, function () use ($elementId, $userId, $scope, $owner, $timeoutInSeconds): ?ElementLock {
            foreach ($this->getLocks($elementId) as $existing) {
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
            );
            $this->store($elementId, $lock);

            return $lock;
        });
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
        $this->redisClient->hdel((string) $this->redisKeyFactory->getElementLockRedisKey($elementId), [$token]);
    }

    public function removeAll(Uuid $elementId): void
    {
        $this->redisClient->del([(string) $this->redisKeyFactory->getElementLockRedisKey($elementId)]);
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
        // the hash outlives its longest lock; expired locks are dropped when it is read
        $this->redisClient->expire($key, self::MAX_TIMEOUT_IN_SECONDS + 60);
    }

    /**
     * @param array<string, string> $entries
     *
     * @return list<ElementLock>
     *
     * @psalm-suppress MixedAssignment
     */
    private function parseEntries(string $key, array $entries): array
    {
        $now = time();
        $locks = [];
        foreach ($entries as $token => $json) {
            $data = json_decode($json, true);
            $lock = is_array($data) ? ElementLock::tryFromArray($data) : null;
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
