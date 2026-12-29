<?php

declare(strict_types=1);

namespace App\Controller\Element;

use App\Attribute\EndpointSupportsEtag;
use App\Attribute\EndpointSupportsGeometryPreference;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\CypherHelper;
use App\Helper\ReadAccessCypherHelper;
use App\Helper\Regex;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CollectionService;
use App\Service\ElementTypeService;
use App\Type\AccessType;
use App\Type\ElementType;
use App\Type\EtagType;
use App\Type\Response\CollectionResponse;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Types\CypherList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

class GetParentsController extends AbstractController
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private CollectionService $collectionService,
        private AuthProvider $authProvider,
        private AccessChecker $accessChecker,
        private ElementTypeService $elementTypeService,
        private Client404NotFoundExceptionFactory $client404NotFoundExceptionFactory,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    #[Route(
        '/{id}/parents',
        name: 'get-parents',
        requirements: [
            'id' => Regex::ELEMENT_ID_CONTROLLER,
        ],
        methods: ['GET']
    )]
    #[EndpointSupportsEtag(EtagType::PARENTS_COLLECTION)]
    #[EndpointSupportsGeometryPreference]
    public function getParents(string $id): CollectionResponse
    {
        $childId = Uuid::fromString($id);
        $userId = $this->authProvider->getUserId();

        $type = $this->accessChecker->getElementType($childId);
        if (ElementType::RELATION === $type) {
            // relations can not be child nodes
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        if (!$this->accessChecker->hasAccessToElement($userId, $childId, AccessType::READ)) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $label = $this->elementTypeService->resolveNodeLabel($childId);
        if (null === $label) {
            throw $this->client404NotFoundExceptionFactory->createFromTemplate();
        }

        $cypherClient = $this->cypherEntityManager->getClient();

        $res = $cypherClient->runStatement(Statement::create(
            "MATCH (user:User {id: \$userId})\n".
            'MATCH (child:'.CypherHelper::escapeIdentifier($label)." {id: \$childId})\n".
            "MATCH (child)<-[r:OWNS]-(parent)\n".
            ReadAccessCypherHelper::readPathMatch('parent').
            "WITH user, r, parent, path\n".
            "ORDER BY parent.id, r.id\n".
            "WHERE\n".
            "  user.id = parent.id\n".
            "  OR\n".
            "  path IS NOT NULL\n".
            "WITH parent, collect(DISTINCT r.id) AS rCol\n".
            "WITH parent, collect(parent.id) + collect(rCol) AS row\n".
            "WITH collect(DISTINCT row) AS allRows, count(parent) AS totalCount\n".
            "UNWIND allRows AS row\n".
            "RETURN row[0] AS parent, row[1] AS r, totalCount\n".
            "ORDER BY parent\n".
            "SKIP \$skip\n".
            'LIMIT $limit',
            [
                'userId' => $userId->toString(),
                'childId' => $childId->toString(),
                'skip' => ($this->collectionService->getCurrentPage() - 1) * $this->collectionService->getPageSize(),
                'limit' => $this->collectionService->getPageSize(),
            ]
        ));
        $totalCount = 0;
        $nodeIds = [];
        $relationIds = [];
        if (count($res) > 0) {
            $totalCount = $res->first()->get('totalCount');
            if (!is_int($totalCount)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property totalCount as int, not %s.', get_debug_type($totalCount))); // @codeCoverageIgnore
            }
            foreach ($res as $resultSet) {
                $rawParent = $resultSet->get('parent');
                if (!is_string($rawParent)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property parent as string, not %s.', get_debug_type($rawParent))); // @codeCoverageIgnore
                }
                $nodeIds[] = Uuid::fromString($rawParent);
                $rawRelations = $resultSet->get('r');
                if (!($rawRelations instanceof CypherList)) {
                    throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property r as CypherList, not %s.', get_debug_type($rawRelations))); // @codeCoverageIgnore
                }
                foreach ($rawRelations as $relationId) {
                    if (!is_string($relationId)) {
                        throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property r.item as string, not %s.', get_debug_type($relationId))); // @codeCoverageIgnore
                    }
                    $relationIds[] = Uuid::fromString($relationId);
                }
            }
        }

        return $this->collectionService->buildCollectionFromIds($nodeIds, $relationIds, $totalCount);
    }
}
