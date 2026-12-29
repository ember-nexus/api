<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\RedisKeyFactory;
use App\Service\ElementTypeService;
use App\Service\RequestIdService;
use App\Type\ExternalId;
use App\Type\ExternalIdClaim;
use App\Type\Uuid;
use Predis\Client as RedisClient;
use Predis\ClientContextInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolves external ids and reserves them for new elements. An element is created in three steps: claim the external id
 * (a pending mapping and a lock), write the element, {@see complete()} the claim, or {@see abort()} it.
 *
 * A pending mapping whose lock is free belongs to a request which never finished, it is taken over.
 */
class ExternalIdService
{
    public const int LOCK_TTL_IN_MILLISECONDS = 300_000;

    public function __construct(
        private ExternalIdStore $externalIdStore,
        private ElementTypeService $elementTypeService,
        private RedisClient $redisClient,
        private RedisKeyFactory $redisKeyFactory,
        private RequestIdService $requestIdService,
        private LoggerInterface $logger,
        private Client409ConflictExceptionFactory $client409ConflictExceptionFactory,
    ) {
    }

    public function resolve(ExternalId $externalId): ?Uuid
    {
        return $this->resolveMany([$externalId])[$externalId->toString()] ?? null;
    }

    /**
     * @param list<ExternalId> $externalIds
     *
     * @return array<string, Uuid> by external id, without the unknown ones
     */
    public function resolveMany(array $externalIds): array
    {
        $byId = [];
        foreach ($externalIds as $externalId) {
            $byId[$externalId->toString()] = $externalId;
        }
        $resolved = [];
        foreach ($this->externalIdStore->find(array_keys($byId)) as $id => $mapping) {
            // a hash collision must never address the element of another key
            if (null === $byId[$id]->key || $byId[$id]->key === $mapping['key']) {
                $resolved[$id] = Uuid::fromString($mapping['elementId']);
            }
        }

        return $resolved;
    }

    /**
     * @param list<ExternalId> $externalIds different external ids with keys
     *
     * @return array<string, ExternalIdClaim> by external id
     */
    public function claim(array $externalIds): array
    {
        $claims = [];
        $locked = [];
        $results = $this->lock($externalIds);
        foreach ($externalIds as $index => $externalId) {
            if (null === $results[$index]) {
                $claims[$externalId->toString()] = $this->refuse($externalId, null, "Another request is currently creating the element with the external id '%s', please retry once it has finished.");
                continue;
            }
            $locked[] = ['externalId' => $externalId, 'elementId' => Uuid::generate()];
        }

        $existing = $this->externalIdStore->insertPending($locked);
        $mappings = $this->externalIdStore->find(array_keys($existing));
        $known = [];
        foreach ($locked as ['externalId' => $externalId, 'elementId' => $elementId]) {
            $id = $externalId->toString();
            $mapping = $mappings[$id] ?? null;
            if (null === $mapping) {
                $claims[$id] = new ExternalIdClaim($externalId, $elementId);
                continue;
            }
            if ($mapping['key'] !== $externalId->key) {
                $claims[$id] = $this->refuse($externalId, null, "The external id '%s' is used by another key already.");
                $this->release($id);
                continue;
            }
            $storedId = Uuid::fromString($mapping['elementId']);
            if ($this->elementTypeService->elementExists($storedId)) {
                // also finishes mappings of requests which stopped after writing the element
                $known[] = $id;
                $claims[$id] = $this->refuse($externalId, $storedId, "An element with the external id '%s' exists already.");
                $this->release($id);
                continue;
            }
            // a pending mapping keeps its id, a finished one belonged to a deleted element whose id is not used again
            if ($mapping['done']) {
                $this->externalIdStore->reassign($externalId, $elementId);
                $claims[$id] = new ExternalIdClaim($externalId, $elementId);
                continue;
            }
            $claims[$id] = new ExternalIdClaim($externalId, $storedId);
        }
        $this->externalIdStore->markDone($known);

        return $claims;
    }

    /**
     * Restarts the lifetime of the locks of claims which are still in use.
     *
     * @param list<ExternalIdClaim> $claims
     */
    public function refresh(array $claims): void
    {
        $keys = array_map(fn (ExternalIdClaim $claim): string => $this->getLockKey($claim->externalId->toString()), $claims);
        if ([] === $keys) {
            return;
        }
        $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->pexpire($key, self::LOCK_TTL_IN_MILLISECONDS);
            }
        });
    }

    /**
     * Called once the elements of the claims were written.
     *
     * @param list<ExternalIdClaim> $claims successful claims
     */
    public function complete(array $claims): void
    {
        $ids = array_map(static fn (ExternalIdClaim $claim): string => $claim->externalId->toString(), $claims);
        $this->externalIdStore->markDone($ids);
        foreach ($ids as $id) {
            $this->release($id);
        }
    }

    /**
     * Called if the elements of the claims could not be written. Never throws, it runs while another error is handled.
     *
     * @param list<ExternalIdClaim> $claims successful claims
     */
    public function abort(array $claims): void
    {
        try {
            $unused = [];
            foreach ($claims as $claim) {
                // a partially written element keeps its mapping, so that it is not created twice
                if (null !== $claim->elementId && !$this->elementTypeService->elementExists($claim->elementId)) {
                    $unused[$claim->externalId->toString()] = $claim->elementId->toString();
                }
            }
            $this->externalIdStore->delete($unused);
            foreach ($claims as $claim) {
                $this->release($claim->externalId->toString());
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to release claimed external ids.', ['exception' => $throwable]);
        }
    }

    private function refuse(ExternalId $externalId, ?Uuid $elementId, string $detail): ExternalIdClaim
    {
        return new ExternalIdClaim($externalId, $elementId, $this->client409ConflictExceptionFactory->createFromDetail(sprintf($detail, $externalId->toString())));
    }

    /**
     * @param list<ExternalId> $externalIds
     *
     * @return list<mixed> null for every lock which is held already
     */
    private function lock(array $externalIds): array
    {
        if ([] === $externalIds) {
            return [];
        }
        $token = $this->requestIdService->getRequestId()->toString();
        $keys = array_map(fn (ExternalId $externalId): string => $this->getLockKey($externalId->toString()), $externalIds);
        /** @var list<mixed> $results */
        $results = $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys, $token): void {
            foreach ($keys as $key) {
                $pipe->set($key, $token, 'PX', self::LOCK_TTL_IN_MILLISECONDS, 'NX');
            }
        });

        return $results;
    }

    private function release(string $externalId): void
    {
        // same race as in ElementRequestLockService::release(), accepted for the same reasons
        $key = $this->getLockKey($externalId);
        if ($this->redisClient->get($key) === $this->requestIdService->getRequestId()->toString()) {
            $this->redisClient->del([$key]);
        }
    }

    private function getLockKey(string $externalId): string
    {
        return (string) $this->redisKeyFactory->getExternalIdLockRedisKey($externalId);
    }
}
