<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Security\AccessChecker;
use App\Type\AccessType;
use Closure;
use Syndesi\ElasticDataStructures\Type\Document;

/**
 * Calculates the direct groups and users with search access of all elements and writes them to their search documents.
 * This is only possible once a backup is loaded completely, as access can be inherited through any element.
 */
class BackupSearchAccessService
{
    public function __construct(
        private ElementIdPageService $elementIdPageService,
        private AccessChecker $accessChecker,
        private BulkElementWriterService $bulkElementWriterService,
    ) {
    }

    public function updateAllElements(): void
    {
        $this->update('node', $this->elementIdPageService->getNodeLabels(), $this->elementIdPageService->getNodeIdPages(...));
        $this->update('relation', $this->elementIdPageService->getRelationTypes(), $this->elementIdPageService->getRelationIdPages(...));
    }

    /**
     * @param list<string>                                          $types
     * @param Closure(string): iterable<int, array<string, string>> $getIdPages
     */
    private function update(string $kind, array $types, Closure $getIdPages): void
    {
        /** @var array<string, array{index: string, internalId: string}> $batch by id */
        $batch = [];
        foreach ($types as $type) {
            foreach ($getIdPages($type) as $ids) {
                foreach ($ids as $id => $internalId) {
                    $batch[$id] = ['index' => sprintf('%s_%s', $kind, strtolower($type)), 'internalId' => $internalId];
                    if (count($batch) >= ElementIdPageService::PAGE_SIZE) {
                        $this->write($kind, $batch);
                        $batch = [];
                    }
                }
            }
        }
        $this->write($kind, $batch);
    }

    /**
     * @param array<string, array{index: string, internalId: string}> $batch by id
     */
    private function write(string $kind, array $batch): void
    {
        if ([] === $batch) {
            return;
        }
        $internalIds = array_column($batch, 'internalId');
        $access = 'node' === $kind
            ? $this->accessChecker->getDirectAccessToNodes($internalIds, AccessType::SEARCH)
            : $this->accessChecker->getDirectAccessToRelations($internalIds, AccessType::SEARCH);
        $documents = [];
        foreach ($batch as $id => $element) {
            $documents[] = (new Document())
                ->setIdentifier($id)
                ->setIndex($element['index'])
                ->addProperties([
                    '_groupsWithSearchAccess' => $access[$id]['groups'] ?? [],
                    '_usersWithSearchAccess' => $access[$id]['users'] ?? [],
                ]);
        }
        $this->bulkElementWriterService->mergeSearchDocuments($documents);
    }
}
