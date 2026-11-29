<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\NodeElementInterface;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\AccessGrantingRelationTypeHelper;
use App\Helper\CypherHelper;
use App\Security\AccessChecker;
use App\Type\AccessType;
use App\Type\ElementAccess;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Calculates who is allowed to do what with an element, e.g. for GET /{id}/access.
 *
 * The rules of who holds an access type are the ones of the {@see AccessChecker}, nothing new is decided here. For nodes
 * the groups and users which hold the access themselves are loaded ("direct" holders, their members are covered by
 * them). Relations are made of two nodes and the access to them is combined from both: this needs the full set of
 * members on both sides, so those are expanded first. Afterwards both kinds are treated the same: only principals which
 * the caller can read are shown, hidden groups are replaced by their readable members, and a principal is dropped from
 * an access type if a listed group already covers it, see {@see AccessListReducer}.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 *
 * @phpstan-type Holders array{groups: list<string>, users: list<string>, expanded: bool}
 * @phpstan-type Members array{groups: array<string, true>, users: array<string, true>}
 */
class ElementAccessListService
{
    /**
     * Members which are loaded to combine the access of the two nodes of a relation, per query.
     */
    private const int EXPANSION_LIMIT = 50;

    /**
     * @var array<string, Members>
     */
    private array $closureMemo = [];
    private bool $truncated = false;

    public function __construct(
        private AccessChecker $accessChecker,
        private ElementTypeService $elementTypeService,
        private ElementManager $elementManager,
        private ElementAccessMembershipService $membershipService,
        private AccessListReducer $reducer,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private ParameterBagInterface $bag,
        private CypherEntityManager $cypherEntityManager,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * @param Uuid|null $principalId if given, the answer only covers this user or group, which has to exist
     */
    public function getAccess(Uuid $callerId, Uuid $elementId, ?Uuid $principalId = null): ElementAccess
    {
        $this->closureMemo = [];
        $this->truncated = false;

        $holders = $this->loadHolders($elementId);
        $anonymousId = $this->getAnonymousUserId();
        $public = null !== $anonymousId && $this->accessChecker->hasAccessToElement($anonymousId, $elementId, AccessType::READ);

        $access = null === $principalId
            ? $this->listAccess($callerId, $holders, $anonymousId)
            : $this->checkPrincipal($principalId, $elementId, $holders);

        $limited = $this->reducer->limit($access, $this->emberNexusConfiguration->getElementAccessMaxPrincipals());
        $principals = $this->describePrincipals($limited['access'], $anonymousId);
        $listed = [];
        foreach ($limited['access'] as $accessType => $ids) {
            $listed[$accessType] = array_values(array_filter($ids, static fn (string $id): bool => isset($principals[$id])));
        }

        return new ElementAccess($elementId, $public, $this->wasTruncated() || $limited['truncated'], $listed, $principals);
    }

    /**
     * @return AccessType[] in the order of the response
     */
    public static function getAccessTypes(): array
    {
        return [AccessType::READ, AccessType::SEARCH, AccessType::CREATE, AccessType::UPDATE, AccessType::DELETE, AccessType::GOVERN, AccessType::EXECUTE];
    }

    private function wasTruncated(): bool
    {
        return $this->truncated;
    }

    private function getAnonymousUserId(): ?Uuid
    {
        $anonymousUserId = $this->bag->get('anonymousUserUUID');
        if (!is_string($anonymousUserId)) {
            return null;
        }
        if (!Uuid::isValid($anonymousUserId)) {
            return null;
        }

        return Uuid::fromString($anonymousUserId);
    }

    /**
     * @return array<string, Holders> by lowercase access type
     */
    private function loadHolders(Uuid $elementId): array
    {
        $resolved = $this->elementTypeService->resolve($elementId);
        $relationEnds = null;
        if (null !== $resolved && $resolved->isRelation()) {
            $relationEnds = $this->getRelationEnds($elementId, $resolved->getType());
        }

        $holders = [];
        foreach (self::getAccessTypes() as $accessType) {
            $key = strtolower($accessType->value);
            if (null === $resolved) {
                $holders[$key] = ['groups' => [], 'users' => [], 'expanded' => false];
            } elseif ($resolved->isNode()) {
                $holders[$key] = [
                    'groups' => array_values(array_map(static fn (Uuid $id): string => $id->toString(), $this->accessChecker->getDirectGroupsWithAccessToNode($elementId, $accessType))),
                    'users' => array_values(array_map(static fn (Uuid $id): string => $id->toString(), $this->accessChecker->getDirectUsersWithAccessToNode($elementId, $accessType))),
                    'expanded' => false,
                ];
            } elseif (null === $relationEnds) {
                $holders[$key] = ['groups' => [], 'users' => [], 'expanded' => true];
            } else {
                $holders[$key] = $this->getRelationHolders($accessType, $resolved->getType(), $relationEnds['start'], $relationEnds['end']);
            }
        }

        return $holders;
    }

    /**
     * @return array{start: Uuid, end: Uuid}|null
     */
    private function getRelationEnds(Uuid $relationId, string $relationType): ?array
    {
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (start)-[element:'.CypherHelper::escapeIdentifier($relationType).' {id: $elementId}]->(end) RETURN start.id AS startId, end.id AS endId',
            ['elementId' => $relationId->toString()]
        ));
        if (1 !== $res->count()) {
            return null;
        }
        $rawStartId = $res->first()->get('startId');
        $rawEndId = $res->first()->get('endId');
        if (!is_string($rawStartId) || !is_string($rawEndId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return properties startId and endId as string, not %s and %s.', get_debug_type($rawStartId), get_debug_type($rawEndId))); // @codeCoverageIgnore
        }

        return ['start' => Uuid::fromString($rawStartId), 'end' => Uuid::fromString($rawEndId)];
    }

    /**
     * Mirrors the rules of {@see AccessChecker::hasAccessToElement()} for relations:
     *
     * - READ needs READ on both nodes.
     * - SEARCH, CREATE, GOVERN and EXECUTE need the access on both nodes.
     * - UPDATE and DELETE only modify the start node, so they need the access on the start node and READ on the end node.
     * - Grant relations (OWNS, IS_IN_GROUP, HAS_X_ACCESS) are changed by whoever can read them, and deleted by whoever can
     *   additionally govern their end node without any condition, even without DELETE access to the start node.
     *
     * @return Holders
     */
    private function getRelationHolders(AccessType $accessType, string $relationType, Uuid $startId, Uuid $endId): array
    {
        $isGrant = AccessGrantingRelationTypeHelper::isAccessGrantingRelationType($relationType);
        $readBoth = $this->intersect($this->getClosure($startId, AccessType::READ), $this->getClosure($endId, AccessType::READ));

        $members = match ($accessType) {
            AccessType::READ => $readBoth,
            AccessType::SEARCH, AccessType::CREATE, AccessType::GOVERN, AccessType::EXECUTE => $this->intersect($this->getClosure($startId, $accessType), $this->getClosure($endId, $accessType)),
            AccessType::UPDATE => $isGrant ? $readBoth : $this->intersect($this->getClosure($startId, $accessType), $this->getClosure($endId, AccessType::READ)),
            AccessType::DELETE => $this->getRelationDeleteMembers($isGrant, $readBoth, $startId, $endId),
        };

        return ['groups' => array_map('strval', array_keys($members['groups'])), 'users' => array_map('strval', array_keys($members['users'])), 'expanded' => true];
    }

    /**
     * @param Members $readBoth
     *
     * @return Members
     */
    private function getRelationDeleteMembers(bool $isGrant, array $readBoth, Uuid $startId, Uuid $endId): array
    {
        $deleteStart = $this->intersect($this->getClosure($startId, AccessType::DELETE), $this->getClosure($endId, AccessType::READ));
        if (!$isGrant) {
            return $deleteStart;
        }
        $governEnd = $this->intersect($readBoth, $this->getClosure($endId, AccessType::GOVERN, true));

        return [
            'groups' => $deleteStart['groups'] + $governEnd['groups'],
            'users' => $deleteStart['users'] + $governEnd['users'],
        ];
    }

    /**
     * @param Members $a
     * @param Members $b
     *
     * @return Members
     */
    private function intersect(array $a, array $b): array
    {
        return [
            'groups' => array_intersect_key($a['groups'], $b['groups']),
            'users' => array_intersect_key($a['users'], $b['users']),
        ];
    }

    /**
     * Every group and user which has the access to the node, including all members of the groups which hold it.
     *
     * @return Members
     */
    private function getClosure(Uuid $nodeId, AccessType $accessType, bool $unconditionalOnly = false): array
    {
        $key = $nodeId->toString().'|'.$accessType->value.'|'.($unconditionalOnly ? 'u' : 'c');
        if (isset($this->closureMemo[$key])) {
            return $this->closureMemo[$key];
        }
        $groups = array_values(array_map(static fn (Uuid $id): string => $id->toString(), $this->accessChecker->getDirectGroupsWithAccessToNode($nodeId, $accessType, $unconditionalOnly)));
        $users = array_values(array_map(static fn (Uuid $id): string => $id->toString(), $this->accessChecker->getDirectUsersWithAccessToNode($nodeId, $accessType, $unconditionalOnly)));
        $members = $this->membershipService->getMembers($groups, self::EXPANSION_LIMIT);
        if ($members['truncated']) {
            $this->truncated = true;
        }

        return $this->closureMemo[$key] = [
            'groups' => array_fill_keys([...$groups, ...$members['groups']], true),
            'users' => array_fill_keys([...$users, ...$members['users']], true),
        ];
    }

    /**
     * @param array<string, Holders> $holders
     *
     * @return array<string, list<string>>
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function listAccess(Uuid $callerId, array $holders, ?Uuid $anonymousId): array
    {
        $allIds = [];
        foreach ($holders as $holder) {
            foreach ([...$holder['groups'], ...$holder['users']] as $id) {
                $allIds[$id] = true;
            }
        }
        $visible = [];
        foreach ($this->accessChecker->checkUserAccessToMultipleElements($callerId, array_map(Uuid::fromString(...), array_map('strval', array_keys($allIds)))) as $readable) {
            $visible[$readable->toString()] = true;
        }
        if (null !== $anonymousId && isset($allIds[$anonymousId->toString()])) {
            // the id and name of the anonymous user are public, see GET /me
            $visible[$anonymousId->toString()] = true;
        }

        $maxPrincipals = $this->emberNexusConfiguration->getElementAccessMaxPrincipals();
        /** @var array<string, array{groups: list<string>, users: list<string>, truncated: bool}> $readableMembersMemo */
        $readableMembersMemo = [];
        $candidates = [];
        $candidateIds = [];
        foreach ($holders as $key => $holder) {
            $groups = [];
            $users = [];
            foreach ($holder['groups'] as $groupId) {
                if (isset($visible[$groupId])) {
                    $groups[] = $groupId;
                    continue;
                }
                if ($holder['expanded']) {
                    continue;
                }
                $readableMembersMemo[$groupId] ??= $this->membershipService->getReadableMembers($callerId, $groupId, $maxPrincipals);
                $this->truncated = $this->truncated || $readableMembersMemo[$groupId]['truncated'];
                $groups = [...$groups, ...$readableMembersMemo[$groupId]['groups']];
                $users = [...$users, ...$readableMembersMemo[$groupId]['users']];
            }
            foreach ($holder['users'] as $userId) {
                if (isset($visible[$userId])) {
                    $users[] = $userId;
                }
            }
            $candidates[$key] = ['groups' => array_values(array_unique($groups)), 'users' => array_values(array_unique($users))];
            foreach ([...$candidates[$key]['groups'], ...$candidates[$key]['users']] as $id) {
                $candidateIds[$id] = true;
            }
        }

        $ancestors = $this->membershipService->getAncestors(array_map('strval', array_keys($candidateIds)));
        $access = [];
        foreach ($candidates as $key => $candidate) {
            $reduced = $this->reducer->reduce($candidate['groups'], $candidate['users'], $ancestors);
            $ids = [...$reduced['groups'], ...$reduced['users']];
            sort($ids, SORT_STRING);
            $access[$key] = $ids;
        }

        return $access;
    }

    /**
     * @param array<string, Holders> $holders
     *
     * @return array<string, list<string>>
     */
    private function checkPrincipal(Uuid $principalId, Uuid $elementId, array $holders): array
    {
        $principal = $principalId->toString();
        $isGroup = 'Group' === $this->elementTypeService->resolveNodeLabel($principalId);

        $ancestors = [];
        if ($isGroup) {
            $groupIds = [$principal];
            foreach ($holders as $holder) {
                $groupIds = [...$groupIds, ...$holder['groups']];
            }
            $ancestors = $this->membershipService->getAncestors(array_values(array_unique($groupIds)));
        }

        $access = [];
        foreach (self::getAccessTypes() as $accessType) {
            $key = strtolower($accessType->value);
            if ($isGroup) {
                // the members of the group get the access if the group, or a group it is a member of, holds it
                $has = in_array($principal, $holders[$key]['groups'], true)
                    || [] !== array_intersect($ancestors[$principal] ?? [], $holders[$key]['groups']);
            } else {
                $has = $this->accessChecker->hasAccessToElement($principalId, $elementId, $accessType);
            }
            $access[$key] = $has ? [$principal] : [];
        }

        return $access;
    }

    /**
     * @param array<string, list<string>> $access
     *
     * @return array<string, array{type: string, name: ?string, anonymous?: true}>
     */
    private function describePrincipals(array $access, ?Uuid $anonymousId): array
    {
        $ids = [];
        foreach ($access as $accessIds) {
            foreach ($accessIds as $id) {
                $ids[$id] = true;
            }
        }
        if ([] === $ids) {
            return [];
        }
        $principals = [];
        foreach ($this->elementManager->getElements(array_map(Uuid::fromString(...), array_map('strval', array_keys($ids)))) as $element) {
            $elementId = $element instanceof NodeElementInterface ? $element->getId() : null;
            if (!($element instanceof NodeElementInterface) || null === $elementId) {
                continue;
            }
            /** @psalm-suppress MixedAssignment */
            $name = $element->getProperty('name');
            $principal = ['type' => (string) $element->getLabel(), 'name' => is_string($name) ? $name : null];
            if (null !== $anonymousId && $elementId->equals($anonymousId)) {
                $principal['anonymous'] = true;
            }
            $principals[$elementId->toString()] = $principal;
        }
        ksort($principals, SORT_STRING);

        return $principals;
    }
}
