<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementRequestLockService;
use App\Service\RequestIdService;
use Predis\Client as RedisClient;

/**
 * Serializes the moves of elements which own other elements. Two of them at once, e.g. `a` into `b` and `b` into `a`,
 * could each pass the cycle check and together create a loop which nobody owns.
 */
class WebDavMoveLockService
{
    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private RequestIdService $requestIdService,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if another move holds the lock
     */
    public function acquire(): ?string
    {
        $token = $this->requestIdService->getRequestId()->toString();
        $result = $this->redisClient->set((string) $this->redisKeyFactory->getWebDavMoveLockRedisKey(), $token, 'PX', ElementRequestLockService::TTL_IN_MILLISECONDS, 'NX');

        return null === $result ? null : $token;
    }

    public function release(string $token): void
    {
        $key = (string) $this->redisKeyFactory->getWebDavMoveLockRedisKey();
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }
}
