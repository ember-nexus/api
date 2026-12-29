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
 *
 * Refusals are 409 conflicts, their extension member `externalIdStatus` tells them apart, see the constants `STATUS_*`.
 */
class ExternalIdService
{
    public const int LOCK_TTL_IN_MILLISECONDS = 300_000;

    // the element is there, sending the creation again is pointless
    public const string STATUS_EXISTS = 'exists';
    // another request is creating it and may still fail, so the creation has to be sent again
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_KEY_COLLISION = 'keyCollision';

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
                $claims[$externalId->toString()] = $this->refuse($externalId, null, self::STATUS_PENDING, "Another request is currently creating the element with the external id '%s', please retry once it has finished.");
                continue;
            }
            $locked[] = ['externalId' => $externalId, 'elementId' => Uuid::generate()];
        }

        try {
            return [...$claims, ...$this->claimLocked($locked)];
        } catch (Throwable $throwable) {
            // nothing was claimed, so nobody else would remove what was inserted or release the locks before they expire.
            // Only mappings which point to the ids generated above are removed, those of earlier requests stay.
            $this->deleteQuietly(array_column(array_map(
                static fn (array $item): array => [$item['externalId']->toString(), $item['elementId']->toString()],
                $locked
            ), 1, 0));
            $this->releaseQuietly(array_map(static fn (array $item): string => $item['externalId']->toString(), $locked));
            throw $throwable;
        }
    }

    /**
     * @param list<array{externalId: ExternalId, elementId: Uuid}> $locked external ids whose locks this request holds
     *
     * @return array<string, ExternalIdClaim> by external id
     */
    private function claimLocked(array $locked): array
    {
        $claims = [];
        $existing = $this->externalIdStore->insertPending($locked);
        $mappings = $this->externalIdStore->find(array_keys($existing));
        $known = [];
        $refused = [];
        foreach ($locked as ['externalId' => $externalId, 'elementId' => $elementId]) {
            $id = $externalId->toString();
            $mapping = $mappings[$id] ?? null;
            if (null === $mapping) {
                $claims[$id] = new ExternalIdClaim($externalId, $elementId);
                continue;
            }
            if ($mapping['key'] !== $externalId->key) {
                $claims[$id] = $this->refuse($externalId, null, self::STATUS_KEY_COLLISION, "The external id '%s' is used by another key already.");
                $refused[] = $id;
                continue;
            }
            $storedId = Uuid::fromString($mapping['elementId']);
            if ($this->elementTypeService->elementExists($storedId)) {
                // also finishes mappings of requests which stopped after writing the element
                $known[] = $id;
                $claims[$id] = $this->refuse($externalId, $storedId, self::STATUS_EXISTS, "An element with the external id '%s' exists already.");
                $refused[] = $id;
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
        $this->markDoneQuietly($known);
        $this->release($refused);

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
     * Called once the elements of the claims were written. Never throws, the client has to learn that they exist.
     *
     * @param list<ExternalIdClaim> $claims successful claims
     */
    public function complete(array $claims): void
    {
        $ids = array_map(static fn (ExternalIdClaim $claim): string => $claim->externalId->toString(), $claims);
        $this->markDoneQuietly($ids);
        $this->releaseQuietly($ids);
    }

    /**
     * Called if the elements of the claims could not be written. Never throws, it runs while another error is handled.
     *
     * @param list<ExternalIdClaim> $claims successful claims
     */
    public function abort(array $claims): void
    {
        $unused = [];
        try {
            foreach ($claims as $claim) {
                // a partially written element keeps its mapping, so that it is not created twice
                if (null !== $claim->elementId && !$this->elementTypeService->elementExists($claim->elementId)) {
                    $unused[$claim->externalId->toString()] = $claim->elementId->toString();
                }
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to check the elements of claimed external ids.', ['exception' => $throwable]);
        }
        $this->deleteQuietly($unused);
        $this->releaseQuietly(array_map(static fn (ExternalIdClaim $claim): string => $claim->externalId->toString(), $claims));
    }

    private function refuse(ExternalId $externalId, ?Uuid $elementId, string $status, string $detail): ExternalIdClaim
    {
        return new ExternalIdClaim($externalId, $elementId, $this->client409ConflictExceptionFactory->createFromDetail(
            sprintf($detail, $externalId->toString()),
            ['externalIdStatus' => $status]
        ));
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

    /**
     * A mapping which stays pending is finished by the next claim of its external id.
     *
     * @param list<string> $externalIds
     */
    private function markDoneQuietly(array $externalIds): void
    {
        try {
            $this->externalIdStore->markDone($externalIds);
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to finish the mappings of external ids.', ['exception' => $throwable]);
        }
    }

    /**
     * @param array<string, string> $elementIds element id by external id
     */
    private function deleteQuietly(array $elementIds): void
    {
        try {
            $this->externalIdStore->delete($elementIds);
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to remove the mappings of external ids.', ['exception' => $throwable]);
        }
    }

    /**
     * For the handling of another error, which this one must not replace.
     *
     * @param list<string> $externalIds
     */
    private function releaseQuietly(array $externalIds): void
    {
        try {
            $this->release($externalIds);
        } catch (Throwable $throwable) {
            $this->logger->error('Unable to release the locks of external ids.', ['exception' => $throwable]);
        }
    }

    /**
     * Releases the locks which this request holds.
     *
     * @param list<string> $externalIds
     */
    private function release(array $externalIds): void
    {
        if ([] === $externalIds) {
            return;
        }
        $keys = array_map($this->getLockKey(...), $externalIds);
        // same race as in ElementRequestLockService::release(), accepted for the same reasons
        /** @var list<mixed> $tokens */
        $tokens = $this->redisClient->pipeline(static function (ClientContextInterface $pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->get($key);
            }
        });
        $token = $this->requestIdService->getRequestId()->toString();
        $held = array_values(array_filter($keys, static fn (int $index): bool => $tokens[$index] === $token, ARRAY_FILTER_USE_KEY));
        if ([] !== $held) {
            $this->redisClient->del($held);
        }
    }

    private function getLockKey(string $externalId): string
    {
        return (string) $this->redisKeyFactory->getExternalIdLockRedisKey($externalId);
    }
}
