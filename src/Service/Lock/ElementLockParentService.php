<?php

declare(strict_types=1);

namespace App\Service\Lock;

use App\Helper\CypherHelper;
use App\Service\ElementTypeService;
use App\Type\Uuid;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * Finds the folders whose members change if an element is deleted: locks of `File` and `Folder` elements protect the
 * removal of their members (RFC 4918, section 7.4).
 */
class ElementLockParentService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementTypeService $elementTypeService,
    ) {
    }

    /**
     * @return list<Uuid> the `File` and `Folder` elements which lose a member: the owners of a node, or the start node of
     *                    an `OWNS` relation
     */
    public function getFolderIds(Uuid $elementId): array
    {
        $label = $this->elementTypeService->resolveNodeLabel($elementId);
        if (null !== $label) {
            $pattern = sprintf('(folder)-[:OWNS]->(:%s {id: $id})', CypherHelper::escapeIdentifier($label));
        } elseif ('OWNS' === $this->elementTypeService->resolveRelationType($elementId)) {
            $pattern = '(folder)-[:OWNS {id: $id}]->()';
        } else {
            return [];
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf('MATCH %s WHERE folder:File OR folder:Folder RETURN DISTINCT folder.id AS id', $pattern),
            ['id' => $elementId->toString()]
        ));
        $folderIds = [];
        foreach ($result as $row) {
            $folderId = $row->get('id');
            if (is_string($folderId)) {
                $folderIds[] = Uuid::fromString($folderId);
            }
        }

        return $folderIds;
    }
}
