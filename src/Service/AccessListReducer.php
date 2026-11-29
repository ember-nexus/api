<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Pure logic which turns the holders of one access type into the short list shown to the user, no database involved.
 */
class AccessListReducer
{
    /**
     * Drops every group which is (transitively) a member of another listed group, and every user which is
     * (transitively) a member of a listed group: their access is already covered by that group. Done per access type,
     * a user who is covered for READ by a group may still hold UPDATE on their own.
     *
     * @param list<string>                $groupIds
     * @param list<string>                $userIds
     * @param array<string, list<string>> $ancestors id of a group or user => ids of the groups it is transitively a member of
     *
     * @return array{groups: list<string>, users: list<string>} sorted ascending
     */
    public function reduce(array $groupIds, array $userIds, array $ancestors): array
    {
        $listedGroups = array_fill_keys($groupIds, true);

        $groups = [];
        foreach (array_keys($listedGroups) as $groupId) {
            if (!$this->isCoveredByOtherGroup($groupId, $listedGroups, $ancestors)) {
                $groups[] = $groupId;
            }
        }

        $users = [];
        foreach (array_keys(array_fill_keys($userIds, true)) as $userId) {
            $covered = false;
            foreach ($ancestors[$userId] ?? [] as $ancestor) {
                if (isset($listedGroups[$ancestor])) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $users[] = $userId;
            }
        }

        sort($groups, SORT_STRING);
        sort($users, SORT_STRING);

        return ['groups' => $groups, 'users' => $users];
    }

    /**
     * @param array<string, true>         $listedGroups
     * @param array<string, list<string>> $ancestors
     */
    private function isCoveredByOtherGroup(string $groupId, array $listedGroups, array $ancestors): bool
    {
        foreach ($ancestors[$groupId] ?? [] as $ancestor) {
            if ($ancestor === $groupId || !isset($listedGroups[$ancestor])) {
                continue;
            }
            // groups which are members of each other cover each other: only the smallest id stays
            if (in_array($groupId, $ancestors[$ancestor] ?? [], true) && $groupId < $ancestor) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Keeps at most $maxPrincipals distinct principals. Access types are walked in the given order, ids ascending, so the
     * result is deterministic. A principal which is already kept is always kept for further access types.
     *
     * @param array<string, list<string>> $access
     *
     * @return array{access: array<string, list<string>>, truncated: bool}
     */
    public function limit(array $access, int $maxPrincipals): array
    {
        $kept = [];
        $truncated = false;
        $limited = [];
        foreach ($access as $accessType => $ids) {
            $limited[$accessType] = [];
            foreach ($ids as $id) {
                if (!isset($kept[$id])) {
                    if (count($kept) >= $maxPrincipals) {
                        $truncated = true;
                        continue;
                    }
                    $kept[$id] = true;
                }
                $limited[$accessType][] = $id;
            }
        }

        return ['access' => $limited, 'truncated' => $truncated];
    }
}
