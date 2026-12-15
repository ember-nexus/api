<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\Helper\CypherHelper;
use App\Service\ElementTypeService;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Types\CypherList;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

class WebDavTreeRepository implements WebDavTreeRepositoryInterface
{
    private const string RETURN_CLAUSE = <<<'CYPHER'
        RETURN
          c.id AS id,
          c.name AS name,
          labels(c) AS labels,
          coalesce(c.hasFile, false) AS hasFile,
          EXISTS { (c)-[:OWNS]->(g) WHERE 'File' IN labels(g) OR g.hasFile = true } AS ownsFileLike
        CYPHER;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementTypeService $elementTypeService,
    ) {
    }

    public function getNode(Uuid $id): ?WebDavNode
    {
        $label = $this->elementTypeService->resolveNodeLabel($id);
        if (null === $label) {
            return null;
        }
        $nodes = $this->run(
            sprintf("MATCH (c:%s {id: \$id})\n%s", CypherHelper::escapeIdentifier($label), self::RETURN_CLAUSE),
            ['id' => $id->toString()]
        );

        return $nodes[0] ?? null;
    }

    public function getChildren(Uuid $parentId, ?int $limit = null): array
    {
        return $this->runForParent($parentId, '', [], $limit);
    }

    public function findChildren(Uuid $parentId, array $names, array $idTails): array
    {
        return $this->runForParent(
            $parentId,
            'WHERE c.name IN $names OR any(tail IN $idTails WHERE c.id ENDS WITH tail)',
            ['names' => $names, 'idTails' => $idTails]
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<WebDavNode>
     */
    private function runForParent(Uuid $parentId, string $where, array $parameters, ?int $limit = null): array
    {
        $label = $this->elementTypeService->resolveNodeLabel($parentId);
        if (null === $label) {
            return [];
        }

        return $this->run(
            sprintf(
                "MATCH (p:%s {id: \$parentId})-[:OWNS]->(c)\n%s\n%s\nORDER BY c.id%s",
                CypherHelper::escapeIdentifier($label),
                $where,
                self::RETURN_CLAUSE,
                null === $limit ? '' : sprintf("\nLIMIT %d", $limit)
            ),
            ['parentId' => $parentId->toString()] + $parameters
        );
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<WebDavNode>
     */
    private function run(string $query, array $parameters): array
    {
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create($query, $parameters));
        $nodes = [];
        foreach ($result as $row) {
            $rawId = $row->get('id');
            if (!is_string($rawId) || !Uuid::isValid($rawId)) {
                continue;
            }
            $labels = $row->get('labels');
            $labels = $labels instanceof CypherList ? $labels->toArray() : [];
            $nodes[] = new WebDavNode(
                Uuid::fromString($rawId),
                $row->get('name'),
                in_array('Folder', $labels, true),
                in_array('File', $labels, true),
                true === $row->get('ownsFileLike'),
                true === $row->get('hasFile'),
            );
        }

        return $nodes;
    }
}
