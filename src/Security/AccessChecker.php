<?php

declare(strict_types=1);

namespace App\Security;

use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\AccessGrantingRelationTypeHelper;
use App\Helper\CypherHelper;
use App\Helper\ReadAccessCypherHelper;
use App\Service\AccessResultCacheService;
use App\Service\CapabilityReadAccessService;
use App\Service\ElementTypeService;
use App\Type\AccessType;
use App\Type\ElementType;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassLength")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[WithMonologChannel('audit')]
class AccessChecker
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private AuthProvider $authProvider,
        private LoggerInterface $logger,
        private ElementTypeService $elementTypeService,
        private AccessResultCacheService $accessResultCacheService,
        private CapabilityReadAccessService $capabilityReadAccessService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * Escaped label of the node, null if there is no node with this id. Matching nodes by label lets Neo4j use the
     * id index of that label instead of scanning all nodes.
     */
    private function getEscapedNodeLabel(Uuid $nodeId): ?string
    {
        $label = $this->elementTypeService->resolveNodeLabel($nodeId);

        return null === $label ? null : CypherHelper::escapeIdentifier($label);
    }

    /**
     * Escaped type of the relation, null if there is no relation with this id.
     */
    private function getEscapedRelationType(Uuid $relationId): ?string
    {
        $type = $this->elementTypeService->resolveRelationType($relationId);

        return null === $type ? null : CypherHelper::escapeIdentifier($type);
    }

    /**
     * @return Uuid[]
     */
    public function getUsersGroups(Uuid $userId): array
    {
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (user:User {id: $userId})-[:IS_IN_GROUP*1..]->(group:Group) RETURN group.id',
            [
                'userId' => $userId->toString(),
            ]
        ));
        $groupIds = [];
        foreach ($res as $row) {
            $rawGroupId = $row->get('group.id');
            if (!is_string($rawGroupId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property group.id as string, not %s.', get_debug_type($rawGroupId))); // @codeCoverageIgnore
            }
            $groupIds[] = Uuid::fromString($rawGroupId);
        }

        return $groupIds;
    }

    /**
     * Whether the user reaches the node only through ownership and group membership or through read access relations
     * without any condition (onLabel, onParentLabel, onState, onCreatedByUser). Ownership passes such access on to every
     * owned element, so it also holds for all children of the node.
     *
     * @param string $escapedLabel label of the node, already escaped for the use in a query
     */
    public function hasUnconditionalReadAccessToNode(Uuid $userId, Uuid $nodeId, string $escapedLabel): bool
    {
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (element:'.$escapedLabel." {id: \$elementId})\n".
            ReadAccessCypherHelper::unconditionalReadPathMatch('element').
            "WITH path\n".
            "WHERE path IS NOT NULL\n".
            "RETURN count(path) AS count\n".
            'LIMIT 1;',
            [
                'userId' => $userId->toString(),
                'elementId' => $nodeId->toString(),
            ]
        ));

        return $res->count() > 0 && $res->first()->get('count') > 0;
    }

    /**
     * Checks the access of the user to many nodes of one label with one query and remembers the granted ones for the
     * rest of the request, see {@see hasAccessToElement()}. Only access without any condition is found, everything
     * else stays unknown and is checked by {@see hasAccessToElement()} on its own, so that this never changes an answer.
     *
     * @param list<string> $nodeIds
     *
     * @return list<string> the ids of the nodes to which the user holds the access without any condition
     */
    public function rememberUnconditionalAccessToNodes(Uuid $userId, string $label, array $nodeIds, AccessType $accessType): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $match = "MATCH (user:User {id: \$userId})\n".
            "UNWIND \$ids AS elementId\n".
            'MATCH (element:'.CypherHelper::escapeIdentifier($label)." {id: elementId})\n";
        if (AccessType::READ === $accessType) {
            $query = $match.
                ReadAccessCypherHelper::unconditionalReadPathMatch('element').
                "WITH user, element, path\n".
                "WHERE user.id = element.id OR path IS NOT NULL\n".
                'RETURN DISTINCT element.id AS elementId';
        } else {
            $accessRelation = sprintf('HAS_%s_ACCESS', $accessType->value);
            $query = $match.
                sprintf("WHERE user.id = element.id OR EXISTS {\n  MATCH path=(element)<-[:OWNS|%s*%d..]-()<-[:IS_IN_GROUP*0..]-(user)\n", $accessRelation, $this->getMinimumAccessRelationsHops($accessType)).
                "  WHERE ALL(relation IN relationships(path) WHERE\n".
                "    type(relation) IN ['IS_IN_GROUP', 'OWNS']\n".
                "    OR (type(relation) = '".$accessRelation."' AND relation.onLabel IS NULL AND relation.onParentLabel IS NULL AND relation.onState IS NULL AND relation.onCreatedByUser IS NULL)\n".
                "  )\n".
                "}\n".
                'RETURN DISTINCT element.id AS elementId';
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create($query, [
            'userId' => $userId->toString(),
            'ids' => $nodeIds,
        ]));
        $grantedIds = [];
        foreach ($result as $row) {
            $rawElementId = $row->get('elementId');
            if (!is_string($rawElementId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property elementId as string, not %s.', get_debug_type($rawElementId))); // @codeCoverageIgnore
            }
            $grantedIds[] = $rawElementId;
            $this->accessResultCacheService->set($userId, Uuid::fromString($rawElementId), $accessType, true);
        }

        return $grantedIds;
    }

    /**
     * Whether the user holds the access on the node without any condition (onLabel, onParentLabel, onState,
     * onCreatedByUser): through their own user node, ownership, group membership and unconditional access relations
     * only. Access which depends on a condition may only cover a part of what the node owns, so it must not be passed
     * on or edited by its holder, as that could widen it.
     */
    public function hasUnconditionalAccessToNode(Uuid $userId, Uuid $nodeId, AccessType $accessType): bool
    {
        if ($userId->toString() === $nodeId->toString()) {
            return true;
        }
        $label = $this->getEscapedNodeLabel($nodeId);
        if (null === $label) {
            return false;
        }
        if (AccessType::READ === $accessType) {
            return $this->hasUnconditionalReadAccessToNode($userId, $nodeId, $label);
        }
        $accessRelation = sprintf('HAS_%s_ACCESS', $accessType->value);
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (element:'.$label." {id: \$elementId})\n".
            sprintf('OPTIONAL MATCH path=(element)<-[:OWNS|%s*%d..]-()<-[:IS_IN_GROUP*0..]-(user)'."\n", $accessRelation, $this->getMinimumAccessRelationsHops($accessType)).
            "WHERE\n".
            "  ALL(relation IN relationships(path) WHERE\n".
            "    type(relation) = \"IS_IN_GROUP\"\n".
            "    OR\n".
            "    type(relation) = \"OWNS\"\n".
            "    OR\n".
            "    (\n".
            '      type(relation) = "'.$accessRelation."\"\n".
            "      AND relation.onLabel IS NULL\n".
            "      AND relation.onParentLabel IS NULL\n".
            "      AND relation.onState IS NULL\n".
            "      AND relation.onCreatedByUser IS NULL\n".
            "    )\n".
            "  )\n".
            "WITH path\n".
            "WHERE path IS NOT NULL\n".
            'RETURN count(path) AS count;',
            [
                'userId' => $userId->toString(),
                'elementId' => $nodeId->toString(),
            ]
        ));

        return $res->count() > 0 && $res->first()->get('count') > 0;
    }

    /**
     * Answers are remembered for the rest of the request, see AccessResultCacheService.
     */
    public function hasAccessToElement(Uuid $userId, Uuid $elementId, AccessType $accessType): bool
    {
        // the scope of a job adds the elements of the job to the access of its worker user; not remembered, as it is no
        // result of the access graph
        $jobScope = $this->authProvider->getJobScope();
        if (null !== $jobScope && $jobScope->userId->equals($userId) && $jobScope->contains($elementId)) {
            return true;
        }
        $remembered = $this->accessResultCacheService->get($userId, $elementId, $accessType);
        if (null !== $remembered) {
            return $remembered;
        }
        $hasAccess = $this->checkAccessToElement($userId, $elementId, $accessType);
        if (!$hasAccess) {
            $this->logAccessDenied($userId, $elementId, $accessType);
        }
        $this->accessResultCacheService->set($userId, $elementId, $accessType, $hasAccess);

        return $hasAccess;
    }

    private function checkAccessToElement(Uuid $userId, Uuid $elementId, AccessType $accessType): bool
    {
        if (ElementType::NODE === $this->getElementType($elementId)) {
            if (AccessType::READ === $accessType) {
                return $this->hasCapabilityReadAccessToNode($userId, $elementId) || $this->hasReadAccessToNode($userId, $elementId);
            }

            return $this->hasGeneralAccessToNode($userId, $elementId, $accessType);
        }
        if (AccessType::READ === $accessType) {
            return $this->hasCapabilityReadAccessToRelation($userId, $elementId) ?? $this->hasReadAccessToRelation($userId, $elementId);
        }
        if (AccessType::UPDATE === $accessType || AccessType::DELETE === $accessType) {
            return $this->hasWriteAccessToRelation($userId, $elementId, $accessType);
        }

        return $this->hasGeneralAccessToRelation($userId, $elementId, $accessType);
    }

    /**
     * Nodes which a capability of the current request makes readable, see {@see CapabilityReadAccessService}.
     */
    private function hasCapabilityReadAccessToNode(Uuid $userId, Uuid $nodeId): bool
    {
        if ([] === $this->capabilityReadAccessService->getReadableLabels($userId)) {
            return false;
        }

        return $this->capabilityReadAccessService->canReadLabel($userId, $this->elementTypeService->resolveNodeLabel($nodeId));
    }

    /**
     * A relation is readable if both of its nodes are. If a capability makes one of them readable, the graph query of
     * {@see hasReadAccessToRelation()} can't decide it, the nodes are checked one by one instead.
     *
     * @return bool|null null if no capability is involved and the graph decides
     */
    private function hasCapabilityReadAccessToRelation(Uuid $userId, Uuid $relationId): ?bool
    {
        if ([] === $this->capabilityReadAccessService->getReadableLabels($userId)) {
            return null;
        }
        $relationType = $this->getEscapedRelationType($relationId);
        if (null === $relationType) {
            return null;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (start)-[element:'.$relationType.' {id: $elementId}]->(end) RETURN start.id AS startId, end.id AS endId',
            ['elementId' => $relationId->toString()]
        ));
        if (1 !== $res->count()) {
            return null;
        }
        $rawStartId = $res->first()->get('startId');
        $rawEndId = $res->first()->get('endId');
        if (!is_string($rawStartId) || !is_string($rawEndId)) {
            return null;
        }
        $startId = Uuid::fromString($rawStartId);
        $endId = Uuid::fromString($rawEndId);
        if (!$this->hasCapabilityReadAccessToNode($userId, $startId) && !$this->hasCapabilityReadAccessToNode($userId, $endId)) {
            return null;
        }

        return $this->hasAccessToElement($userId, $startId, AccessType::READ) && $this->hasAccessToElement($userId, $endId, AccessType::READ);
    }

    /**
     * Changing or deleting a relation only modifies its start node, therefore the user needs UPDATE/DELETE access to
     * the start node, but only READ access to the end node. This mirrors creating a relation, which requires CREATE
     * access to the start node and READ access to the end node.
     */
    public function hasWriteAccessToRelation(Uuid $userId, Uuid $elementId, AccessType $accessType): bool
    {
        $relationType = $this->getEscapedRelationType($elementId);
        if (null === $relationType) {
            return false;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            'MATCH (start)-[element:'.$relationType.' {id: $elementId}]->(end) RETURN start.id, end.id',
            [
                'elementId' => $elementId->toString(),
            ]
        ));
        if (1 !== $res->count()) {
            return false;
        }
        $rawStartId = $res->first()->get('start.id');
        $rawEndId = $res->first()->get('end.id');
        if (!is_string($rawStartId) || !is_string($rawEndId)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return properties start.id and end.id as string, not %s and %s.', get_debug_type($rawStartId), get_debug_type($rawEndId))); // @codeCoverageIgnore
        }

        $startId = Uuid::fromString($rawStartId);
        $endId = Uuid::fromString($rawEndId);
        $ordinaryAccess = $this->hasGeneralAccessToNode($userId, $startId, $accessType) && $this->hasReadAccessToNode($userId, $endId);
        $type = $this->elementTypeService->resolveRelationType($elementId);
        if (null === $type || !AccessGrantingRelationTypeHelper::isAccessGrantingRelationType($type)) {
            return $ordinaryAccess;
        }
        // Grant relations (OWNS, IS_IN_GROUP, HAS_X_ACCESS) are statements about their end node. Whoever may see
        // the relation, i.e. both of its nodes, may delete it if they govern the end node, even without delete access
        // to the start node. Changing it needs the same plus the checks of AccessGrantingRelationGuardService, which
        // answer with 403; here, seeing the relation is enough.
        if (AccessType::UPDATE === $accessType) {
            return $this->hasReadAccessToRelation($userId, $elementId);
        }

        return $ordinaryAccess || ($this->hasReadAccessToRelation($userId, $elementId) && $this->hasUnconditionalAccessToNode($userId, $endId, AccessType::GOVERN));
    }

    /**
     * Logged on the dedicated, always-flushed `audit` channel instead of regular request logging (see monolog.yaml).
     */
    private function logAccessDenied(Uuid $userId, Uuid $elementId, AccessType $accessType): void
    {
        $this->logger->notice(
            'Access to element was denied.',
            [
                'elementId' => $elementId->toString(),
                'accessType' => $accessType->value,
                'client' => [
                    'user' => $this->authProvider->isAnonymous() ? 'anonymous' : $userId->toString(),
                    'token' => $this->authProvider->getTokenId()?->toString(),
                ],
            ]
        );
    }

    /**
     * UPDATE/DELETE/GOVERN/EXECUTE require an explicit OWNS/HAS_X_ACCESS relation, not just group membership.
     */
    private function getMinimumAccessRelationsHops(AccessType $accessType): int
    {
        if (in_array($accessType, [AccessType::UPDATE, AccessType::DELETE, AccessType::GOVERN, AccessType::EXECUTE], true)) {
            return 1;
        }

        return 0;
    }

    /**
     * Read access of the user to the nodes with the given ids, which all have the given (escaped) label.
     */
    private function buildReadAccessToNodesQuery(string $escapedLabel): string
    {
        return
            "MATCH (user:User {id: \$userId})\n".
            "UNWIND \$ids AS elementId\n".
            'MATCH (element:'.$escapedLabel." {id: elementId})\n".
            ReadAccessCypherHelper::readPathMatch('element').
            "WITH user, element, path\n".
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR path IS NOT NULL\n".
            'RETURN element.id AS elementId;';
    }

    public function hasReadAccessToNode(Uuid $userId, Uuid $elementId): bool
    {
        $label = $this->getEscapedNodeLabel($elementId);
        if (null === $label) {
            return false;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (element:'.$label." {id: \$elementId})\n".
            ReadAccessCypherHelper::readPathMatch('element').
            "WITH user, element, path\n".
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR\n".
            "  path IS NOT NULL\n".
            'RETURN count(*) as count;',
            [
                'userId' => $userId->toString(),
                'elementId' => $elementId->toString(),
            ]
        ));
        if (1 !== $res->count()) {
            return false;
        }
        if (0 === $res->first()->get('count')) {
            return false;
        }

        return true;
    }

    public function hasGeneralAccessToNode(Uuid $userId, Uuid $elementId, AccessType $accessType): bool
    {
        $label = $this->getEscapedNodeLabel($elementId);
        if (null === $label) {
            return false;
        }
        $minimumRelationsHops = $this->getMinimumAccessRelationsHops($accessType);
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (element:'.$label." {id: \$elementId})\n".
            sprintf('OPTIONAL MATCH (element)<-[relations:OWNS|HAS_%s_ACCESS*%d..]-()<-[:IS_IN_GROUP*0..]-(user)'."\n", $accessType->value, $minimumRelationsHops).
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR\n".
            "  ALL(relation in relations WHERE\n".
            "    type(relation) = \"OWNS\"\n".
            "    OR\n".
            "    (\n".
            '      type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "      AND\n".
            "      (\n".
            "        relation.onLabel IS NULL\n".
            "        OR\n".
            "        relation.onLabel IN labels(element)\n".
            "      )\n".
            "      AND\n".
            "      (\n".
            "        relation.onParentLabel IS NULL\n".
            "        OR\n".
            '        '.ReadAccessCypherHelper::parentLabelMatches('relation', 'element')."\n".
            "      )\n".
            "      AND\n".
            "      (\n".
            "        relation.onState IS NULL\n".
            "        OR\n".
            "        (element)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "      )\n".
            "      AND\n".
            "      (\n".
            "        relation.onCreatedByUser IS NULL\n".
            "        OR\n".
            "        element.createdBy = user.id\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "WITH user, element, relations\n".
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR\n".
            "  relations IS NOT NULL\n".
            'RETURN count(*) as count;',
            [
                'userId' => $userId->toString(),
                'elementId' => $elementId->toString(),
            ]
        ));
        if (1 !== $res->count()) {
            return false;
        }
        if (0 === $res->first()->get('count')) {
            return false;
        }

        return true;
    }

    public function hasReadAccessToRelation(Uuid $userId, Uuid $elementId): bool
    {
        $relationType = $this->getEscapedRelationType($elementId);
        if (null === $relationType) {
            return false;
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (start)-[element:'.$relationType." {id: \$elementId}]->(end)\n".
            'OPTIONAL MATCH (start)<-[startRelations:OWNS|HAS_'.AccessType::READ->value."_ACCESS*0..]-()<-[:IS_IN_GROUP*0..]-(user)\n".
            'OPTIONAL MATCH (end)<-[endRelations:OWNS|HAS_'.AccessType::READ->value."_ACCESS*0..]-()<-[:IS_IN_GROUP*0..]-(user)\n".
            "WHERE\n".
            "  (\n".
            "    user.id = start.id\n".
            "    OR\n".
            "    ALL(startRelation in startRelations WHERE\n".
            "      type(startRelation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            '        type(startRelation) = "HAS_'.AccessType::READ->value."_ACCESS\"\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onLabel IS NULL\n".
            "          OR\n".
            "          startRelation.onLabel IN labels(start)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('startRelation', 'start')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onState IS NULL\n".
            "          OR\n".
            "          (start)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: startRelation.onState})\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onCreatedByUser IS NULL\n".
            "          OR\n".
            "          start.createdBy = user.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    user.id = end.id\n".
            "    OR    \n".
            "    ALL(endRelation in endRelations WHERE\n".
            "      type(endRelation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            "        (\n".
            "          type(endRelation) = \"HAS_READ_ACCESS\"\n".
            "          OR\n".
            '          type(endRelation) = "'.AccessType::READ->value."\"\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onLabel IS NULL\n".
            "          OR\n".
            "          endRelation.onLabel IN labels(end)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('endRelation', 'end')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onState IS NULL\n".
            "          OR\n".
            "          (end)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: endRelation.onState})\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onCreatedByUser IS NULL\n".
            "          OR\n".
            "          end.createdBy = user.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "WITH user, element, start, end, startRelations, endRelations\n".
            "WHERE\n".
            "  (\n".
            "    user.id = start.id\n".
            "    OR\n".
            "    startRelations IS NOT NULL\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    user.id = end.id\n".
            "    OR\n".
            "    endRelations IS NOT NULL\n".
            "  )\n".
            'RETURN count(*) as count;',
            [
                'userId' => $userId->toString(),
                'elementId' => $elementId->toString(),
            ]
        ));
        if (1 !== $res->count()) {
            return false;
        }
        if (0 === $res->first()->get('count')) {
            return false;
        }

        return true;
    }

    public function hasGeneralAccessToRelation(Uuid $userId, Uuid $elementId, AccessType $accessType): bool
    {
        $relationType = $this->getEscapedRelationType($elementId);
        if (null === $relationType) {
            return false;
        }
        $minimumRelationsHops = $this->getMinimumAccessRelationsHops($accessType);
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (start)-[element:'.$relationType." {id: \$elementId}]->(end)\n".
            sprintf('OPTIONAL MATCH (start)<-[startRelations:OWNS|HAS_%s_ACCESS*%d..]-()<-[:IS_IN_GROUP*0..]-(user)'."\n", $accessType->value, $minimumRelationsHops).
            sprintf('OPTIONAL MATCH (end)<-[endRelations:OWNS|HAS_%s_ACCESS*%d..]-()<-[:IS_IN_GROUP*0..]-(user)'."\n", $accessType->value, $minimumRelationsHops).
            "WHERE\n".
            "  (\n".
            "    user.id = start.id\n".
            "    OR\n".
            "    ALL(startRelation in startRelations WHERE\n".
            "      type(startRelation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            '        type(startRelation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onLabel IS NULL\n".
            "          OR\n".
            "          startRelation.onLabel IN labels(start)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('startRelation', 'start')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onState IS NULL\n".
            "          OR\n".
            "          (start)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: startRelation.onState})\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          startRelation.onCreatedByUser IS NULL\n".
            "          OR\n".
            "          start.createdBy = user.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    user.id = end.id\n".
            "    OR    \n".
            "    ALL(endRelation in endRelations WHERE\n".
            "      type(endRelation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            "        (\n".
            "          type(endRelation) = \"HAS_READ_ACCESS\"\n".
            "          OR\n".
            '          type(endRelation) = "'.$accessType->value."\"\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onLabel IS NULL\n".
            "          OR\n".
            "          endRelation.onLabel IN labels(end)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('endRelation', 'end')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onState IS NULL\n".
            "          OR\n".
            "          (end)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: endRelation.onState})\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          endRelation.onCreatedByUser IS NULL\n".
            "          OR\n".
            "          end.createdBy = user.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "WITH user, element, start, end, startRelations, endRelations\n".
            "WHERE\n".
            "  (\n".
            "    user.id = start.id\n".
            "    OR\n".
            "    startRelations IS NOT NULL\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    user.id = end.id\n".
            "    OR\n".
            "    endRelations IS NOT NULL\n".
            "  )\n".
            'RETURN count(*) as count;',
            [
                'userId' => $userId->toString(),
                'elementId' => $elementId->toString(),
            ]
        ));
        if (1 !== $res->count()) {
            return false;
        }
        if (0 === $res->first()->get('count')) {
            return false;
        }

        return true;
    }

    /**
     * Matching a relation only by its id scans all relations, while the start and end node of an element which was
     * just read or written are known: anchoring the match on them only expands the relations of those two nodes.
     */
    private function getRelationMatchClause(string $escapedRelationType, ?Uuid $startId, ?Uuid $endId): string
    {
        return sprintf(
            'MATCH (start%s)-[element:%s {id: $elementId}]->(end%s)',
            null === $startId ? '' : ' {id: $startId}',
            $escapedRelationType,
            null === $endId ? '' : ' {id: $endId}',
        );
    }

    /**
     * @return array<string, string>
     */
    private function getRelationMatchParameters(Uuid $elementId, ?Uuid $startId, ?Uuid $endId): array
    {
        $parameters = ['elementId' => $elementId->toString()];
        if (null !== $startId) {
            $parameters['startId'] = $startId->toString();
        }
        if (null !== $endId) {
            $parameters['endId'] = $endId->toString();
        }

        return $parameters;
    }

    public function getElementType(Uuid $elementId): ?ElementType
    {
        $resolved = $this->elementTypeService->resolve($elementId);
        if (null === $resolved) {
            return null;
        }

        return $resolved->isNode() ? ElementType::NODE : ElementType::RELATION;
    }

    /**
     * @return array<Uuid>
     */
    public function getDirectGroupsWithAccessToElement(Uuid $elementId, AccessType $accessType): array
    {
        $type = $this->getElementType($elementId);
        if (!$type) {
            return [];
        }
        if (ElementType::NODE === $type) {
            return $this->getDirectGroupsWithAccessToNode($elementId, $accessType);
        }

        return $this->getDirectGroupsWithAccessToRelation($elementId, $accessType);
    }

    /**
     * @note will only return direct groups. I.e. if group a has access to the element through group b, then only group
     *       b will be returned.
     *
     * Groups only count if they hold the access themselves: UPDATE, DELETE and GOVERN need at least one explicit
     * relation, so a group is not listed for its own node, as its members do not get these accesses through it.
     *
     * @param bool $unconditionalOnly if true, only access relations without any condition count
     *
     * @return array<Uuid>
     */
    public function getDirectGroupsWithAccessToNode(Uuid $elementId, AccessType $accessType, bool $unconditionalOnly = false): array
    {
        $label = $this->getEscapedNodeLabel($elementId);
        if (null === $label) {
            return [];
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            $this->buildDirectGroupsToNodeQuery('(element:'.$label.' {id: $elementId})', $accessType, $unconditionalOnly).
            'RETURN group.id;',
            [
                'elementId' => $elementId->toString(),
            ]
        ));
        $groups = [];
        foreach ($res as $row) {
            $rawGroupId = $row->get('group.id');
            if (!is_string($rawGroupId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property group.id as string, not %s.', get_debug_type($rawGroupId))); // @codeCoverageIgnore
            }
            $groups[] = Uuid::fromString($rawGroupId);
        }

        return $groups;
    }

    /**
     * @note will only return direct groups. I.e. if group a has access to the element through group b, then only group
     *       b will be returned.
     *
     * @return array<Uuid>
     */
    public function getDirectGroupsWithAccessToRelation(Uuid $elementId, AccessType $accessType, ?Uuid $startId = null, ?Uuid $endId = null): array
    {
        $relationType = $this->getEscapedRelationType($elementId);
        if (null === $relationType) {
            return [];
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            $this->buildDirectGroupsToRelationQuery($this->getRelationMatchClause($relationType, $startId, $endId), $accessType).
            'RETURN DISTINCT startGroup.id AS group;',
            $this->getRelationMatchParameters($elementId, $startId, $endId)
        ));
        $groups = [];
        foreach ($res as $row) {
            $rawGroup = $row->get('group');
            if (!is_string($rawGroup)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property group as string, not %s.', get_debug_type($rawGroup))); // @codeCoverageIgnore
            }
            $groups[] = Uuid::fromString($rawGroup);
        }

        return $groups;
    }

    /**
     * @return array<Uuid>
     */
    public function getDirectUsersWithAccessToElement(Uuid $elementId, AccessType $accessType): array
    {
        $type = $this->getElementType($elementId);
        if (!$type) {
            return [];
        }
        if (ElementType::NODE === $type) {
            return $this->getDirectUsersWithAccessToNode($elementId, $accessType);
        }

        return $this->getDirectUsersWithAccessToRelation($elementId, $accessType);
    }

    /**
     * @note will only return direct users. I.e. only users which are connected via OWNS-chain. Also, if the user is
     *       connected via groups & owns *and also* satisfies an onCreatedByUser test.
     *
     * @param bool $unconditionalOnly if true, only access relations without any condition count
     *
     * @return array<Uuid>
     */
    public function getDirectUsersWithAccessToNode(Uuid $elementId, AccessType $accessType, bool $unconditionalOnly = false): array
    {
        $label = $this->getEscapedNodeLabel($elementId);
        if (null === $label) {
            return [];
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            $this->buildDirectUsersToNodeQuery('(element:'.$label.' {id: $elementId})', $accessType, $unconditionalOnly).
            'RETURN user.id;',
            [
                'elementId' => $elementId->toString(),
            ]
        ));
        $users = [];
        foreach ($res as $row) {
            $rawUserId = $row->get('user.id');
            if (!is_string($rawUserId)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property user.id as string, not %s.', get_debug_type($rawUserId))); // @codeCoverageIgnore
            }
            $users[] = Uuid::fromString($rawUserId);
        }

        return $users;
    }

    /**
     * @note will only return direct users. I.e. only users which are connected via OWNS-chain. Also, if the user is
     *       connected via groups & owns *and also* satisfies an onCreatedByUser test.
     *
     * @return array<Uuid>
     */
    public function getDirectUsersWithAccessToRelation(Uuid $elementId, AccessType $accessType, ?Uuid $startId = null, ?Uuid $endId = null): array
    {
        $relationType = $this->getEscapedRelationType($elementId);
        if (null === $relationType) {
            return [];
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            $this->buildDirectUsersToRelationQuery($this->getRelationMatchClause($relationType, $startId, $endId), $accessType).
            'RETURN DISTINCT startUser.id AS user;',
            $this->getRelationMatchParameters($elementId, $startId, $endId)
        ));
        $users = [];
        foreach ($res as $row) {
            $rawUser = $row->get('user');
            if (!is_string($rawUser)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property user as string, not %s.', get_debug_type($rawUser))); // @codeCoverageIgnore
            }
            $users[] = Uuid::fromString($rawUser);
        }

        return $users;
    }

    /**
     * Same result as {@see getDirectGroupsWithAccessToNode()} and {@see getDirectUsersWithAccessToNode()} for many nodes,
     * with one query each. The nodes are addressed by their internal element ids, so that the query works for all labels.
     *
     * @param list<string> $internalIds
     *
     * @return array<string, array{groups: list<string>, users: list<string>}> by element id, without nodes to which
     *                                                                         nobody has direct access
     */
    public function getDirectAccessToNodes(array $internalIds, AccessType $accessType): array
    {
        $match = "UNWIND \$internalIds AS internalId\nMATCH (element) WHERE elementId(element) = internalId\n";

        return $this->getDirectAccessToElements(
            $match.$this->buildDirectGroupsToNodeQuery('(element)', $accessType, false).
            'RETURN element.id AS elementId, group.id AS subjectId;',
            $match.$this->buildDirectUsersToNodeQuery('(element)', $accessType, false).
            'RETURN element.id AS elementId, user.id AS subjectId;',
            $internalIds
        );
    }

    /**
     * Same result as {@see getDirectGroupsWithAccessToRelation()} and {@see getDirectUsersWithAccessToRelation()} for
     * many relations, see {@see getDirectAccessToNodes()}.
     *
     * @param list<string> $internalIds
     *
     * @return array<string, array{groups: list<string>, users: list<string>}> by element id, without relations to which
     *                                                                         nobody has direct access
     */
    public function getDirectAccessToRelations(array $internalIds, AccessType $accessType): array
    {
        $match = "UNWIND \$internalIds AS internalId\n";
        $matchClause = 'MATCH (start)-[element]->(end) WHERE elementId(element) = internalId';

        return $this->getDirectAccessToElements(
            $match.$this->buildDirectGroupsToRelationQuery($matchClause, $accessType).
            'RETURN DISTINCT element.id AS elementId, startGroup.id AS subjectId;',
            $match.$this->buildDirectUsersToRelationQuery($matchClause, $accessType).
            'RETURN DISTINCT element.id AS elementId, startUser.id AS subjectId;',
            $internalIds
        );
    }

    /**
     * @param list<string> $internalIds
     *
     * @return array<string, array{groups: list<string>, users: list<string>}>
     */
    private function getDirectAccessToElements(string $groupQuery, string $userQuery, array $internalIds): array
    {
        $access = [];
        foreach (['groups' => $groupQuery, 'users' => $userQuery] as $kind => $query) {
            foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create($query, ['internalIds' => $internalIds])) as $row) {
                $elementId = $row->get('elementId');
                $subjectId = $row->get('subjectId');
                if (!is_string($elementId) || !is_string($subjectId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected cypher response to return properties elementId and subjectId as string.'); // @codeCoverageIgnore
                }
                $access[$elementId] ??= ['groups' => [], 'users' => []];
                $access[$elementId][$kind][] = $subjectId;
            }
        }

        return $access;
    }

    private function buildDirectGroupsToNodeQuery(string $elementPattern, AccessType $accessType, bool $unconditionalOnly): string
    {
        return
            sprintf('MATCH (group:Group)-[relations:OWNS|HAS_%s_ACCESS*%d..]->', $accessType->value, $this->getMinimumAccessRelationsHops($accessType)).$elementPattern."\n".
            "WHERE\n".
            "  ALL(relation in relations WHERE\n".
            "    type(relation) = \"OWNS\"\n".
            "    OR\n".
            "    (\n".
            '      type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "      AND\n".
            ($unconditionalOnly
                ? "      relation.onLabel IS NULL\n      AND relation.onParentLabel IS NULL\n      AND relation.onState IS NULL\n"
                : "      (\n".
                "        relation.onLabel IS NULL\n".
                "        OR\n".
                "        relation.onLabel IN labels(element)\n".
                "      )\n".
                "      AND\n".
                "      (\n".
                "        relation.onParentLabel IS NULL\n".
                "        OR\n".
                '        '.ReadAccessCypherHelper::parentLabelMatches('relation', 'element')."\n".
                "      )\n".
                "      AND\n".
                "      (\n".
                "        relation.onState IS NULL\n".
                "        OR\n".
                "        (element)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
                "      )\n").
            "      AND\n".
            "      relation.onCreatedByUser IS NULL\n".
            "    )\n".
            "  )\n";
    }

    private function buildDirectUsersToNodeQuery(string $elementPattern, AccessType $accessType, bool $unconditionalOnly): string
    {
        return
            'MATCH '.$elementPattern.'<-[relations:OWNS|HAS_'.$accessType->value."_ACCESS*0..]-()<-[groups:IS_IN_GROUP*0..]-(user:User)\n".
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR\n".
            "  (\n".
            "    ALL(relation in relations WHERE\n".
            "      type(relation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            '        type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            ($unconditionalOnly
                ? "        AND relation.onLabel IS NULL\n        AND relation.onParentLabel IS NULL\n        AND relation.onState IS NULL\n        AND relation.onCreatedByUser IS NULL\n"
                : "        AND\n".
            "        (\n".
            "          relation.onLabel IS NULL\n".
            "          OR\n".
            "          relation.onLabel IN labels(element)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('relation', 'element')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onState IS NULL\n".
            "          OR\n".
            "          (element)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onCreatedByUser IS NULL\n".
            "          OR\n".
            "          element.createdBy = user.id\n".
            "        )\n"
            ).
            "      )\n".
            "    )\n".
            "    AND\n".
            "    (\n".
            "      isEmpty(groups)\n".
            ($unconditionalOnly ? '' :
            "      OR\n".
            "      ANY(relation in relations WHERE\n".
            '        type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "        AND\n".
            "        element.createdBy = user.id\n".
            "      )\n").
            "    )\n".
            "  )\n".
            "WITH user, element, relations\n".
            "WHERE\n".
            "  user.id = element.id\n".
            "  OR\n".
            "  relations IS NOT NULL\n";
    }

    private function buildDirectGroupsToRelationQuery(string $matchClause, AccessType $accessType): string
    {
        return
            $matchClause."\n".
            "OPTIONAL MATCH (startGroup:Group)-[startRelations:OWNS|HAS_SEARCH_ACCESS*1..]->(start)\n".
            "OPTIONAL MATCH (endGroup:Group)-[endRelations:OWNS|HAS_READ_ACCESS|HAS_SEARCH_ACCESS*1..]->(end)\n".
            "WHERE\n".
            "  (\n".
            "    startGroup.id = start.id\n".
            "    OR\n".
            "    ALL(relation in startRelations WHERE\n".
            "      type(relation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            '        type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "        AND\n".
            "        (\n".
            "          relation.onLabel IS NULL\n".
            "          OR\n".
            "          relation.onLabel IN labels(start)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('relation', 'start')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onState IS NULL\n".
            "          OR\n".
            "          (start)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "        )\n".
            "        AND\n".
            "        relation.onCreatedByUser IS NULL\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    endGroup.id = end.id\n".
            "    OR\n".
            "    ALL(relation in endRelations WHERE\n".
            "      type(relation) = \"OWNS\"\n".
            "      OR\n".
            "      (\n".
            "        (\n".
            "          type(relation) = \"HAS_READ_ACCESS\"\n".
            "          OR\n".
            '          type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onLabel IS NULL\n".
            "          OR\n".
            "          relation.onLabel IN labels(end)\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onParentLabel IS NULL\n".
            "          OR\n".
            '          '.ReadAccessCypherHelper::parentLabelMatches('relation', 'end')."\n".
            "        )\n".
            "        AND\n".
            "        (\n".
            "          relation.onState IS NULL\n".
            "          OR\n".
            "          (end)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "        )\n".
            "        AND\n".
            "        relation.onCreatedByUser IS NULL\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "WITH element, start, end, startGroup, endGroup, startRelations, endRelations\n".
            "WHERE\n".
            "  startGroup.id = endGroup.id\n".
            "  AND\n".
            "  (\n".
            "    start.id = element.id\n".
            "    OR\n".
            "    startRelations IS NOT NULL\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    end.id = element.id\n".
            "    OR\n".
            "    endRelations IS NOT NULL\n".
            "  )\n";
    }

    private function buildDirectUsersToRelationQuery(string $matchClause, AccessType $accessType): string
    {
        return
            $matchClause."\n".
            "OPTIONAL MATCH (start)<-[startRelations:OWNS|HAS_SEARCH_ACCESS*1..]-()<-[startGroups:IS_IN_GROUP*0..]-(startUser:User)\n".
            "OPTIONAL MATCH (end)<-[endRelations:OWNS|HAS_READ_ACCESS|HAS_SEARCH_ACCESS*1..]-()<-[endGroups:IS_IN_GROUP*0..]-(endUser:User)\n".
            "WHERE\n".
            "  (\n".
            "    startUser.id = start.id\n".
            "    OR\n".
            "    (\n".
            "      ALL(relation in startRelations WHERE\n".
            "        type(relation) = \"OWNS\"\n".
            "        OR\n".
            "        (\n".
            '          type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "          AND\n".
            "          (\n".
            "            relation.onLabel IS NULL\n".
            "            OR\n".
            "            relation.onLabel IN labels(start)\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onParentLabel IS NULL\n".
            "            OR\n".
            '            '.ReadAccessCypherHelper::parentLabelMatches('relation', 'start')."\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onState IS NULL\n".
            "            OR\n".
            "            (start)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onCreatedByUser IS NULL\n".
            "            OR\n".
            "            start.createdBy = startUser.id\n".
            "          )\n".
            "        )\n".
            "      )\n".
            "      AND\n".
            "      (\n".
            "        isEmpty(startGroups)\n".
            "        OR\n".
            "        ANY(relation in startRelations WHERE\n".
            '          type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "          AND\n".
            "          start.createdBy = startUser.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    endUser.id = start.id\n".
            "    OR\n".
            "    (\n".
            "      ALL(relation in endRelations WHERE\n".
            "        type(relation) = \"OWNS\"\n".
            "        OR\n".
            "        (\n".
            "          (\n".
            "            type(relation) = \"HAS_READ_ACCESS\"\n".
            "            OR\n".
            '            type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onLabel IS NULL\n".
            "            OR\n".
            "            relation.onLabel IN labels(end)\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onParentLabel IS NULL\n".
            "            OR\n".
            '            '.ReadAccessCypherHelper::parentLabelMatches('relation', 'end')."\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onState IS NULL\n".
            "            OR\n".
            "            (end)<-[:OWNS*0..]-()-[:HAS_STATE]->(:State {id: relation.onState})\n".
            "          )\n".
            "          AND\n".
            "          (\n".
            "            relation.onCreatedByUser IS NULL\n".
            "            OR\n".
            "            end.createdBy = endUser.id\n".
            "          )\n".
            "        )\n".
            "      )\n".
            "      AND\n".
            "      (\n".
            "        isEmpty(endGroups)\n".
            "        OR\n".
            "        ANY(relation in endRelations WHERE\n".
            "          (\n".
            "            type(relation) = \"HAS_READ_ACCESS\"\n".
            "            OR\n".
            '            type(relation) = "HAS_'.$accessType->value."_ACCESS\"\n".
            "          )\n".
            "          AND\n".
            "          end.createdBy = endUser.id\n".
            "        )\n".
            "      )\n".
            "    )\n".
            "  )\n".
            "WITH element, start, end, startUser, endUser, startRelations, endRelations\n".
            "WHERE\n".
            "  startUser.id = endUser.id\n".
            "  AND\n".
            "  (\n".
            "    start.id = startUser.id\n".
            "    OR\n".
            "    startRelations IS NOT NULL\n".
            "  )\n".
            "  AND\n".
            "  (\n".
            "    end.id = endUser.id\n".
            "    OR\n".
            "    endRelations IS NOT NULL\n".
            "  )\n";
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     *
     * @param Uuid[] $elementIds
     *
     * @return Uuid[]
     */
    public function checkUserAccessToMultipleElements(Uuid $userId, array $elementIds): array
    {
        /**
         * First find the type of all elements, as well as start and end nodes for relationships. Nodes need no query of
         * their own here, the access query below only returns nodes which exist.
         */
        /** @var array<array{id: string, startId: string|null, endId: string|null}> $data */
        $data = [];
        $relationIdsByType = [];
        $nodeLabels = [];
        foreach ($this->elementTypeService->resolveMany($elementIds) as $rawElementId => $resolved) {
            if (null === $resolved) {
                continue;
            }
            if ($resolved->isNode()) {
                $data[] = ['id' => $rawElementId, 'startId' => null, 'endId' => null];
                $nodeLabels[$rawElementId] = $resolved->getType();
            } else {
                $relationIdsByType[$resolved->getType()][] = $rawElementId;
            }
        }
        foreach ($relationIdsByType as $relationType => $relationIds) {
            $res = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                sprintf(
                    'UNWIND $ids AS relationId MATCH (start)-[relation:%s {id: relationId}]->(end) RETURN relation.id AS id, start.id AS startId, end.id AS endId',
                    CypherHelper::escapeIdentifier($relationType)
                ),
                ['ids' => $relationIds]
            ));
            foreach ($res as $row) {
                $rawId = $row->get('id');
                $rawStartId = $row->get('startId');
                $rawEndId = $row->get('endId');
                if (!is_string($rawId) || !is_string($rawStartId) || !is_string($rawEndId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return properties id, startId and endId as string, not %s, %s and %s.', get_debug_type($rawId), get_debug_type($rawStartId), get_debug_type($rawEndId))); // @codeCoverageIgnore
                }
                $data[] = ['id' => $rawId, 'startId' => $rawStartId, 'endId' => $rawEndId];
            }
        }

        /**
         * Select all nodes from the dataset such that access queries can be executed on them. The start and end nodes
         * of relations were not resolved yet, they are resolved in one go as well.
         */
        $nodeIds = [];
        foreach ($data as $row) {
            if (null === $row['startId'] || null === $row['endId']) {
                $nodeIds[$row['id']] = $row['id'];
            } else {
                $nodeIds[$row['startId']] = $row['startId'];
                $nodeIds[$row['endId']] = $row['endId'];
            }
        }
        $missingLabels = [];
        foreach ($nodeIds as $rawNodeId) {
            if (!array_key_exists($rawNodeId, $nodeLabels)) {
                $missingLabels[] = Uuid::fromString($rawNodeId);
            }
        }
        foreach ($this->elementTypeService->resolveMany($missingLabels) as $rawNodeId => $resolved) {
            if (null !== $resolved && $resolved->isNode()) {
                $nodeLabels[$rawNodeId] = $resolved->getType();
            }
        }

        /**
         * Execute access query against all nodes, once per label so the id index of that label can be used.
         */
        /** @var array<string, true> $nodeIdsWithAccess */
        $nodeIdsWithAccess = [];
        $nodeIdsByLabel = [];
        foreach ($nodeIds as $rawNodeId) {
            if (!array_key_exists($rawNodeId, $nodeLabels)) {
                continue;
            }
            // nodes which a capability of the current request makes readable, see CapabilityReadAccessService
            if ($this->capabilityReadAccessService->canReadLabel($userId, $nodeLabels[$rawNodeId])) {
                $nodeIdsWithAccess[$rawNodeId] = true;
                continue;
            }
            $nodeIdsByLabel[$nodeLabels[$rawNodeId]][] = $rawNodeId;
        }
        $accessRows = [];
        foreach ($nodeIdsByLabel as $label => $labelNodeIds) {
            $accessRows[] = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
                $this->buildReadAccessToNodesQuery(CypherHelper::escapeIdentifier($label)),
                [
                    'userId' => $userId->toString(),
                    'ids' => $labelNodeIds,
                ]
            ));
        }

        foreach ($accessRows as $res) {
            foreach ($res as $row) {
                $rawElementId = $row->get('elementId');
                if (!is_string($rawElementId)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property elementId as string, not %s.', get_debug_type($rawElementId))); // @codeCoverageIgnore
                }
                $nodeIdsWithAccess[$rawElementId] = true;
            }
        }

        /**
         * Now filter out nodes from the data array where the user does not have access to all nodes per row.
         */
        /** @var array<string, true> $elementIdsWithAccess */
        $elementIdsWithAccess = [];
        foreach ($data as $row) {
            if (null === $row['startId'] || null === $row['endId']) {
                if (!isset($nodeIdsWithAccess[$row['id']])) {
                    continue;
                }
            } elseif (!isset($nodeIdsWithAccess[$row['startId']]) || !isset($nodeIdsWithAccess[$row['endId']])) {
                continue;
            }
            $elementIdsWithAccess[$row['id']] = true;
        }

        return array_values(array_filter(
            $elementIds,
            static fn (Uuid $elementId): bool => isset($elementIdsWithAccess[$elementId->toString()])
        ));
    }
}
