<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\ReadAccessCypherHelper;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Group membership queries for the element access listing.
 */
class ElementAccessMembershipService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * For every given id which is a user or group: the given groups it is a member of, directly or through other
     * groups. Ids without such groups are left out.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<string>>
     */
    public function getAncestors(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $ancestors = [];
        foreach (['User', 'Group'] as $label) {
            $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                'UNWIND $ids AS id MATCH (member:'.$label." {id: id})-[:IS_IN_GROUP*1..]->(group:Group)\n".
                "WHERE group.id IN \$ids\n".
                'RETURN member.id AS memberId, collect(DISTINCT group.id) AS groupIds;',
                ['ids' => $ids]
            ));
            foreach ($res as $row) {
                $memberId = $row->get('memberId');
                $groupIds = $row->get('groupIds');
                if (!is_string($memberId) || !is_iterable($groupIds)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected cypher response to return memberId as string and groupIds as list.'); // @codeCoverageIgnore
                }
                /** @psalm-suppress MixedAssignment */
                foreach ($groupIds as $groupId) {
                    if (is_string($groupId)) {
                        $ancestors[$memberId][] = $groupId;
                    }
                }
            }
        }

        return $ancestors;
    }

    /**
     * All users and groups which are a member of at least one of the groups, directly or through other groups.
     *
     * @param list<string> $groupIds
     *
     * @return array{groups: list<string>, users: list<string>, truncated: bool} truncated is true if there are more members than $limit
     */
    public function getMembers(array $groupIds, int $limit): array
    {
        if ([] === $groupIds) {
            return ['groups' => [], 'users' => [], 'truncated' => false];
        }

        return $this->readMembers(
            'UNWIND $groupIds AS groupId MATCH (group:Group {id: groupId})<-[:IS_IN_GROUP*1..]-(member)'."\n".
            "WHERE member:User OR member:Group\n".
            "WITH DISTINCT member\n".
            'LIMIT $limit'."\n".
            'RETURN member.id AS id, member:Group AS isGroup;',
            ['groupIds' => $groupIds, 'limit' => $limit + 1],
            $limit
        );
    }

    /**
     * Like getMembers() for a single group, but only returns the members which the user can read.
     *
     * @return array{groups: list<string>, users: list<string>, truncated: bool}
     */
    public function getReadableMembers(Uuid $userId, string $groupId, int $limit): array
    {
        return $this->readMembers(
            "MATCH (user:User {id: \$userId})\n".
            "MATCH (group:Group {id: \$groupId})<-[:IS_IN_GROUP*1..]-(member)\n".
            "WHERE member:User OR member:Group\n".
            "WITH DISTINCT user, member\n".
            ReadAccessCypherHelper::readPathMatch('member').
            "WITH user, member, path\n".
            "WHERE user.id = member.id OR path IS NOT NULL\n".
            "WITH DISTINCT member\n".
            'LIMIT $limit'."\n".
            'RETURN member.id AS id, member:Group AS isGroup;',
            ['userId' => $userId->toString(), 'groupId' => $groupId, 'limit' => $limit + 1],
            $limit
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{groups: list<string>, users: list<string>, truncated: bool}
     */
    private function readMembers(string $query, array $parameters, int $limit): array
    {
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create($query, $parameters));
        $groups = [];
        $users = [];
        $count = 0;
        $truncated = false;
        foreach ($res as $row) {
            if ($count >= $limit) {
                $truncated = true;
                break;
            }
            ++$count;
            $id = $row->get('id');
            if (!is_string($id)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property id as string, not %s.', get_debug_type($id))); // @codeCoverageIgnore
            }
            if (true === $row->get('isGroup')) {
                $groups[] = $id;
            } else {
                $users[] = $id;
            }
        }

        return ['groups' => $groups, 'users' => $users, 'truncated' => $truncated];
    }
}
