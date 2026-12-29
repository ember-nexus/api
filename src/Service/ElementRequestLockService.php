<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Type\RedisKeyFactory;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Predis\ClientContextInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class ElementRequestLockService
{
    // these endpoints have no streamed body (unlike file/upload endpoints), so the default request body timeout
    // (`read_body_idle`, 30s by default) already bounds a well-behaved request; this adds a buffer for processing.
    public const int TTL_IN_MILLISECONDS = 60000;

    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private RequestIdService $requestIdService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if the element is already locked
     */
    public function acquire(Uuid $elementId): ?string
    {
        $token = $this->requestIdService->getRequestId()->toString();
        $result = $this->redisClient->set((string) $this->redisKeyFactory->getElementRequestLockRedisKey($elementId), $token, 'PX', self::TTL_IN_MILLISECONDS, 'NX');

        return null === $result ? null : $token;
    }

    /**
     * Locks many elements with one round trip.
     *
     * @param list<Uuid> $elementIds
     *
     * @return array<string, string> lock token by element id, for every element which could be locked
     */
    public function acquireMany(array $elementIds, int $ttlInMilliseconds): array
    {
        if ([] === $elementIds) {
            return [];
        }
        $token = $this->requestIdService->getRequestId()->toString();
        $keys = array_map(fn (Uuid $id): string => (string) $this->redisKeyFactory->getElementRequestLockRedisKey($id), $elementIds);
        /** @var list<mixed> $results */
        $results = $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys, $token, $ttlInMilliseconds): void {
            foreach ($keys as $key) {
                $pipe->set($key, $token, 'PX', $ttlInMilliseconds, 'NX');
            }
        });
        $tokens = [];
        foreach ($elementIds as $index => $elementId) {
            if (null !== $results[$index]) {
                $tokens[$elementId->toString()] = $token;
            }
        }

        return $tokens;
    }

    /**
     * Restarts the lifetime of locks which are still held.
     *
     * @param array<string, string> $tokens lock token by element id, as returned by {@see acquireMany()}
     *
     * @return array<string, string> the tokens of the locks which are still held
     */
    public function refreshMany(array $tokens, int $ttlInMilliseconds): array
    {
        if ([] === $tokens) {
            return [];
        }
        $keys = array_map(fn (string $id): string => (string) $this->redisKeyFactory->getElementRequestLockRedisKey(Uuid::fromString($id)), array_keys($tokens));
        /** @var list<mixed> $holders */
        $holders = $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->get($key);
            }
        });
        $held = [];
        $heldKeys = [];
        foreach (array_keys($tokens) as $index => $elementId) {
            if ($holders[$index] === $tokens[$elementId]) {
                $held[$elementId] = $tokens[$elementId];
                $heldKeys[] = $keys[$index];
            }
        }
        if ([] !== $heldKeys) {
            // same race as in release(), accepted for the same reasons
            $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($heldKeys, $ttlInMilliseconds): void {
                foreach ($heldKeys as $key) {
                    $pipe->pexpire($key, $ttlInMilliseconds);
                }
            });
        }

        return $held;
    }

    /**
     * Never throws: it runs after elements were written, and the locks expire by themselves.
     *
     * @param array<string, string> $tokens lock token by element id, as returned by {@see acquireMany()}
     */
    public function releaseMany(array $tokens): void
    {
        try {
            foreach ($tokens as $elementId => $token) {
                $this->release(Uuid::fromString($elementId), $token);
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to release element locks of a bulk request.', ['exception' => $throwable]);
        }
    }

    public function release(Uuid $elementId, string $token): void
    {
        // plain GET + DEL instead of a Lua script (EVAL) for simplicity: there is a small race window between the
        // GET and the DEL where the key could expire and be re-acquired by a different request in between, whose
        // lock would then be deleted here instead of this one. This is accepted because the TTL already bounds the
        // damage, and the token is the acquiring request's id, so a collision would require another request to be
        // assigned the exact same request id within that window, which is practically impossible (128 random bits).
        $key = (string) $this->redisKeyFactory->getElementRequestLockRedisKey($elementId);
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }
}
