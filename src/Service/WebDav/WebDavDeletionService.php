<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Helper\CypherHelper;
use App\Service\DescendantDeletionService;
use App\Service\ElementFileRemovalService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\ElementTypeService;
use App\Service\Schema\TypeWriteLockService;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNodeKind;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

/**
 * `DELETE` of WebDAV. Explicit files and folders (types `File` and `Folder`) are deleted; implicit ones only lose
 * their binary, or are protected completely, see the setting `webdav.implicitElements`. The addressed element is
 * handled immediately, the content of a collection by {@see DescendantDeletionService}.
 */
class WebDavDeletionService
{
    public function __construct(
        private DescendantDeletionService $descendantDeletionService,
        private ElementManager $elementManager,
        private ElementService $elementService,
        private ElementTypeService $elementTypeService,
        private ElementFileRemovalService $elementFileRemovalService,
        private TypeWriteLockService $typeWriteLockService,
        private CypherEntityManager $cypherEntityManager,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
    ) {
    }

    /**
     * Everything delete() refuses, without changing anything.
     */
    public function assertCanBeDeleted(Uuid $elementId, WebDavNodeKind $kind): void
    {
        $this->getChildIdsToDelete($elementId, $kind);
    }

    /**
     * Access to the element itself has to be checked by the caller.
     */
    public function delete(Uuid $elementId, WebDavNodeKind $kind): void
    {
        $isImplicit = WebDavNodeKind::IMPLICIT_FILE === $kind || WebDavNodeKind::IMPLICIT_FOLDER === $kind;
        $childIds = $this->getChildIdsToDelete($elementId, $kind);

        $element = $this->elementManager->getElementOrFail($elementId);
        if (!$isImplicit) {
            $this->descendantDeletionService->deleteElement($element);
        } elseif ($this->elementService->hasFile($element)) {
            $this->typeWriteLockService->assertNotLocked($this->elementTypeService->resolveNodeLabel($elementId) ?? '');
            $this->elementFileRemovalService->removeFile($element);
        }

        // only after the element was deleted: if that fails, its content must stay untouched
        $this->descendantDeletionService->scheduleDeletion($elementId, !$isImplicit, $childIds);
    }

    /**
     * @return list<string> the children which are looked at once the element is deleted
     */
    private function getChildIdsToDelete(Uuid $elementId, WebDavNodeKind $kind): array
    {
        $isImplicit = WebDavNodeKind::IMPLICIT_FILE === $kind || WebDavNodeKind::IMPLICIT_FOLDER === $kind;
        if ($isImplicit && $this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly()) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Implicit files and folders are read only in WebDAV.');
        }
        // a deleted element can't own anything anymore, so all of its children are looked at, not only the visible ones
        $childIds = match (true) {
            !$isImplicit => $this->descendantDeletionService->getChildIds($elementId),
            $kind->isCollection() => $this->descendantDeletionService->getVisibleChildIds($elementId),
            default => [],
        };
        if ([] !== $childIds) {
            $this->assertContentCanBeDeleted($elementId);
        }

        return $childIds;
    }

    private function assertContentCanBeDeleted(Uuid $elementId): void
    {
        $this->descendantDeletionService->assertContentCanBeDeleted($elementId);
        if ($this->emberNexusConfiguration->areWebDavImplicitElementsReadOnly() && $this->containsImplicitElement($elementId)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('The collection contains implicit files or folders, which are read only in WebDAV.');
        }
    }

    private function containsImplicitElement(Uuid $elementId): bool
    {
        $label = $this->elementTypeService->resolveNodeLabel($elementId);
        if (null === $label) {
            return false;
        }
        $result = $this->cypherEntityManager->getClient()->runStatement(Statement::create(
            sprintf("MATCH (p:%s {id: \$id})-[:OWNS*1..]->(c)\n", CypherHelper::escapeIdentifier($label)).
            "WHERE NOT c:File AND NOT c:Folder\n".
            "  AND (c.hasFile = true OR EXISTS { (c)-[:OWNS]->(g) WHERE 'File' IN labels(g) OR g.hasFile = true })\n".
            'RETURN c.id LIMIT 1',
            ['id' => $elementId->toString()]
        ));

        return $result->count() > 0;
    }
}
