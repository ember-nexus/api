<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Factory\Type\RedisKeyFactory;
use App\Service\FileCreationLockService;
use App\Service\RequestIdService;
use App\Type\Uuid;
use Predis\Client as RedisClient;

/**
 * Reserves a name within a parent while `PUT` creates a file or `MKCOL` a folder of that name, see {@see FileCreationLockService}.
 */
class WebDavCreationLockService
{
    public function __construct(
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private RequestIdService $requestIdService,
    ) {
    }

    /**
     * @return string|null lock token which has to be passed to {@see release()}, null if the name is already locked
     */
    public function acquire(Uuid $parentId, string $name): ?string
    {
        $token = $this->requestIdService->getRequestId()->toString();
        $result = $this->redisClient->set((string) $this->redisKeyFactory->getWebDavCreationLockRedisKey($parentId, $name), $token, 'PX', FileCreationLockService::TTL_IN_MILLISECONDS, 'NX');

        return null === $result ? null : $token;
    }

    public function release(Uuid $parentId, string $name, string $token): void
    {
        $key = (string) $this->redisKeyFactory->getWebDavCreationLockRedisKey($parentId, $name);
        if ($this->redisClient->get($key) === $token) {
            $this->redisClient->del([$key]);
        }
    }
}
