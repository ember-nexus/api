<?php

declare(strict_types=1);

namespace App\Service\Lock;

use App\Exception\Client423LockedException;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Type\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides whether a request may write to a locked element. Elements without locks can always be written. WebDAV requests
 * may write to a locked one if they submit the token of a lock of the same user, in the `If` header (RFC 4918, section
 * 7.5), see assertCanModify(). Every other request has to use assertNotLocked().
 *
 * Callers have to check access first, so that a lock never reveals an element which the user can't see.
 */
class ElementLockGuardService
{
    public function __construct(
        private ElementLockService $elementLockService,
        private LockTokenService $lockTokenService,
        private Client423LockedExceptionFactory $client423LockedExceptionFactory,
    ) {
    }

    /**
     * @throws Client423LockedException
     */
    public function assertNotLocked(Uuid $elementId): void
    {
        if ([] === $this->elementLockService->getEffectiveLocks($elementId)) {
            return;
        }

        throw $this->createLockedException($elementId);
    }

    /**
     * Like assertNotLocked() for many elements at once.
     *
     * @param list<Uuid> $elementIds
     *
     * @return array<string, Client423LockedException> by the id of every element which must not be changed
     */
    public function getLockedRefusals(array $elementIds): array
    {
        if ([] === $elementIds || !$this->elementLockService->hasAnyLocks()) {
            return [];
        }
        $refusals = [];
        foreach (array_keys($this->elementLockService->getLockedIds($elementIds)) as $id) {
            $refusals[(string) $id] = $this->createLockedException(Uuid::fromString((string) $id));
        }

        return $refusals;
    }

    /**
     * Like assertCanBeRemoved(), assertNoDescendantLocked() and assertNotLocked() for many elements at once.
     *
     * @param list<Uuid>                $elementIds
     * @param array<string, list<Uuid>> $folderIdsById the folders which lose a member, by element id
     *
     * @return array<string, Client423LockedException> by the id of every element which must not be deleted
     */
    public function getRemovalRefusals(array $elementIds, array $folderIdsById): array
    {
        if ([] === $elementIds || !$this->elementLockService->hasAnyLocks()) {
            return [];
        }
        $allFolderIds = [];
        foreach ($folderIdsById as $folderIds) {
            foreach ($folderIds as $folderId) {
                $allFolderIds[$folderId->toString()] = $folderId;
            }
        }
        $lockedFolderIds = $this->elementLockService->getLockedIds(array_values($allFolderIds));
        $withLockedDescendants = $this->elementLockService->getIdsWithLockedDescendants($elementIds);
        $refusals = $this->getLockedRefusals($elementIds);
        foreach ($elementIds as $elementId) {
            $id = $elementId->toString();
            foreach ($folderIdsById[$id] ?? [] as $folderId) {
                if (isset($lockedFolderIds[$folderId->toString()])) {
                    $refusals[$id] = $this->createFolderLockedException($elementId);
                    continue 2;
                }
            }
            if (isset($withLockedDescendants[$id])) {
                $refusals[$id] = $this->createDescendantLockedException($elementId);
            }
        }

        return $refusals;
    }

    private function createLockedException(Uuid $elementId): Client423LockedException
    {
        return $this->client423LockedExceptionFactory->createFromDetail(sprintf("The element with id '%s' is locked, wait until it is unlocked or the lock expires.", $elementId->toString()));
    }

    private function createFolderLockedException(Uuid $elementId): Client423LockedException
    {
        return $this->client423LockedExceptionFactory->createFromDetail(sprintf("The element with id '%s' is part of a locked folder, wait until it is unlocked or the lock expires.", $elementId->toString()));
    }

    private function createDescendantLockedException(Uuid $elementId): Client423LockedException
    {
        return $this->client423LockedExceptionFactory->createFromDetail(sprintf("An element below the element with id '%s' is locked, wait until it is unlocked or the lock expires.", $elementId->toString()));
    }

    /**
     * For endpoints which remove a member from a folder without a way to submit a lock token. The id of the folder is not
     * part of the answer, the user may not be able to see it.
     *
     * @param list<Uuid> $folderIds
     *
     * @throws Client423LockedException
     */
    public function assertCanBeRemoved(Uuid $elementId, array $folderIds): void
    {
        foreach ($folderIds as $folderId) {
            if ([] !== $this->elementLockService->getEffectiveLocks($folderId)) {
                throw $this->createFolderLockedException($elementId);
            }
        }
    }

    /**
     * Like assertCanModify() for a folder whose members change, but the folder is not part of the request, so its id is
     * not part of the answer: the user may not be able to see it.
     *
     * @throws Client423LockedException
     */
    public function assertCanModifyFolderOf(Uuid $userId, Uuid $folderId, Uuid $elementId, Request $request): void
    {
        try {
            $this->assertCanModify($userId, $folderId, $request);
        } catch (Client423LockedException) {
            throw $this->client423LockedExceptionFactory->createFromDetail(sprintf("The element with id '%s' is part of a locked folder. Submit the lock token of your lock of the folder in the header 'If', or wait until the lock expires.", $elementId->toString()));
        }
    }

    /**
     * @throws Client423LockedException
     */
    public function assertCanModify(Uuid $userId, Uuid $elementId, Request $request): void
    {
        $locks = $this->elementLockService->getEffectiveLocks($elementId);
        if ([] === $locks) {
            return;
        }
        $submitted = $this->lockTokenService->getSubmittedTokens($request);
        foreach ($locks as $lock) {
            if ($lock->userId->toString() === $userId->toString() && in_array($lock->token, $submitted, true)) {
                return;
            }
        }

        throw $this->client423LockedExceptionFactory->createFromDetail(sprintf("The element with id '%s' is locked. Submit the lock token of your lock in the header 'If' to change it, or wait until the lock expires.", $elementId->toString()));
    }

    /**
     * Deleting or moving a folder affects everything below it, so locks there count, too (RFC 4918, sections 9.6.1 and
     * 9.9.3). The ids of the locked elements are not part of the answer, the user may not be able to see them.
     *
     * @throws Client423LockedException
     */
    public function assertCanModifyDescendants(Uuid $userId, Uuid $elementId, Request $request): void
    {
        $submitted = $this->lockTokenService->getSubmittedTokens($request);
        foreach ($this->elementLockService->getDescendantLocks($elementId) as $locks) {
            foreach ($locks as $lock) {
                if ($lock->userId->toString() === $userId->toString() && in_array($lock->token, $submitted, true)) {
                    continue 2;
                }
            }

            throw $this->client423LockedExceptionFactory->createFromDetail(sprintf("An element below the element with id '%s' is locked. Submit the lock token of your lock in the header 'If', or wait until the lock expires.", $elementId->toString()));
        }
    }

    /**
     * Like assertCanModifyDescendants() for endpoints without a way to submit a lock token.
     *
     * @throws Client423LockedException
     */
    public function assertNoDescendantLocked(Uuid $elementId): void
    {
        if ([] === $this->elementLockService->getDescendantLocks($elementId)) {
            return;
        }

        throw $this->createDescendantLockedException($elementId);
    }

    /**
     * Like assertCanModify() for work which is done after its request: only the hashes of the submitted tokens are left.
     *
     * @param list<string> $tokenHashes SHA-256 hashes of the lock tokens which the request submitted
     */
    public function canStillModify(Uuid $userId, Uuid $elementId, array $tokenHashes): bool
    {
        $locks = $this->elementLockService->getEffectiveLocks($elementId);
        foreach ($locks as $lock) {
            if ($lock->userId->toString() === $userId->toString() && in_array(hash('sha256', $lock->token), $tokenHashes, true)) {
                return true;
            }
        }

        return [] === $locks;
    }
}
