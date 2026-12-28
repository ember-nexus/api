<?php

declare(strict_types=1);

namespace App\Service\Rendition;

use App\Service\ElementManager;
use App\Service\S3Service;
use App\Service\StorageService;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use AsyncAws\S3\S3Client;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Generator;
use Laudis\Neo4j\Databags\Statement;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Throwable;

/**
 * Finds renditions which are stale, metadata without an object and objects without metadata, for the commands
 * `rendition:check`, `rendition:regenerate` and `rendition:delete`.
 */
class RenditionMaintenanceService
{
    public const int PAGE_SIZE = 500;

    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private ElementManager $elementManager,
        private RenditionService $renditionService,
        private S3Client $s3Client,
        private S3Service $s3Service,
        private StorageService $storageService,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * The ids of the elements which have renditions: the graph database holds `true` as placeholder of the property.
     *
     * @return Generator<int, Uuid>
     */
    public function getElementIdsWithRenditions(): Generator
    {
        foreach (['MATCH (e) WHERE e._renditions = true AND e.id > $cursor RETURN e.id AS id ORDER BY id LIMIT '.self::PAGE_SIZE, 'MATCH ()-[e]->() WHERE e._renditions = true AND e.id > $cursor RETURN e.id AS id ORDER BY id LIMIT '.self::PAGE_SIZE] as $query) {
            $cursor = '';
            do {
                $ids = [];
                foreach ($this->cypherEntityManager->getClient()->runStatement(Statement::create($query, ['cursor' => $cursor])) as $row) {
                    $id = $row->get('id');
                    if (is_string($id)) {
                        $ids[] = $id;
                    }
                }
                foreach ($ids as $id) {
                    yield Uuid::fromString($id);
                }
                $cursor = [] === $ids ? '' : $ids[array_key_last($ids)];
                $fullPage = self::PAGE_SIZE === count($ids);
            } while ($fullPage);
        }
    }

    /**
     * Renditions which were made from another file than the current one.
     *
     * @return Generator<int, array{elementId: Uuid, name: string}>
     */
    public function findStale(?string $name): Generator
    {
        foreach ($this->getElementIdsWithRenditions() as $elementId) {
            $element = $this->elementManager->getElement($elementId);
            if (null === $element) {
                continue;
            }
            $sourceHash = $this->renditionService->getSourceHash($element);
            foreach ($this->renditionService->getMetadata($element) as $renditionName => $metadata) {
                if ((null === $name || $name === $renditionName) && $this->renditionService->isStale($metadata, $sourceHash)) {
                    yield ['elementId' => $elementId, 'name' => $renditionName];
                }
            }
        }
    }

    /**
     * @return Generator<int, array{elementId: Uuid, name: string, metadata: array<string, mixed>}>
     */
    public function findMetadataWithoutObject(?string $name): Generator
    {
        foreach ($this->getElementIdsWithRenditions() as $elementId) {
            $element = $this->elementManager->getElement($elementId);
            if (null === $element) {
                continue;
            }
            foreach ($this->renditionService->getMetadata($element) as $renditionName => $metadata) {
                if (null !== $name && $name !== $renditionName) {
                    continue;
                }
                $extension = is_string($metadata['extension'] ?? null) ? $metadata['extension'] : '';
                if (!$this->s3Service->existsFile($this->renditionService->createFileOperation($elementId, $renditionName, $extension))) {
                    yield ['elementId' => $elementId, 'name' => $renditionName, 'metadata' => $metadata];
                }
            }
        }
    }

    /**
     * Objects of the rendition bucket which no `_renditions` metadata describes. The element id is null for objects
     * whose key does not name an element.
     *
     * @return Generator<int, array{key: string, elementId: Uuid|null}>
     */
    public function findOrphanedObjects(?string $name): Generator
    {
        $currentId = null;
        $expectedFiles = [];
        foreach ($this->s3Client->listObjectsV2(['Bucket' => $this->emberNexusConfiguration->getFileS3RenditionBucket()])->getContents() as $object) {
            $key = $object->getKey();
            if (null === $key) {
                continue;
            }
            $segments = explode('/', $key);
            $file = $segments[count($segments) - 1];
            if (null !== $name && !str_starts_with($file, $name.'.')) {
                continue;
            }
            $elementId = $this->parseElementId($segments[count($segments) - 2] ?? '');
            if (null === $elementId) {
                yield ['key' => $key, 'elementId' => null];
                continue;
            }
            if ($currentId !== $elementId->toString()) {
                $currentId = $elementId->toString();
                $expectedFiles = $this->getExpectedFiles($elementId);
            }
            if (!in_array($file, $expectedFiles, true)) {
                yield ['key' => $key, 'elementId' => $elementId];
            }
        }
    }

    public function deleteObject(string $key): void
    {
        $this->s3Service->deleteFile(new FileOperation($this->emberNexusConfiguration->getFileS3RenditionBucket(), $key));
    }

    /**
     * @return list<string> file names in the rendition folder of the element
     */
    private function getExpectedFiles(Uuid $elementId): array
    {
        $element = $this->elementManager->getElement($elementId);
        if (null === $element) {
            return [];
        }
        $files = [];
        foreach ($this->renditionService->getMetadata($element) as $name => $metadata) {
            $extension = is_string($metadata['extension'] ?? null) ? $metadata['extension'] : '';
            $files[] = $this->storageService->appendExtension($name, '' === $extension ? 'bin' : $extension);
        }

        return $files;
    }

    private function parseElementId(string $segment): ?Uuid
    {
        try {
            return Uuid::fromString($segment);
        } catch (Throwable) {
            return null;
        }
    }
}
