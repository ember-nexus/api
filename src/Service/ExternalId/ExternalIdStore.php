<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Type\ExternalId;
use App\Type\Uuid;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\WriteError;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

/**
 * The global MongoDB collection which maps external ids to elements. Its `_id` provides the lookup and the uniqueness.
 * Type names can't start with `_`, so it never clashes with the collection of an element type.
 *
 * @psalm-type Mapping = array{elementId: string, key: list<string>, done: bool}
 */
class ExternalIdStore
{
    public const string COLLECTION = '_externalId';
    public const string STATE_PENDING = 'pending';
    public const string STATE_DONE = 'done';

    private const int DUPLICATE_KEY_ERROR = 11000;

    public function __construct(
        private MongoEntityManager $mongoEntityManager,
    ) {
    }

    /**
     * @param list<string> $ids external ids in their string form
     *
     * @return array<string, Mapping> by external id
     */
    public function find(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $mappings = [];
        $documents = $this->getCollection()->find(
            ['_id' => ['$in' => $ids]],
            ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        );
        /** @var array{_id: string, elementId: string, key: list<string>, state: string} $document */
        foreach ($documents as $document) {
            $mappings[$document['_id']] = [
                'elementId' => $document['elementId'],
                'key' => $document['key'],
                'done' => self::STATE_DONE === $document['state'],
            ];
        }

        return $mappings;
    }

    /**
     * Inserts pending mappings with one unordered write.
     *
     * @param list<array{externalId: ExternalId, elementId: Uuid}> $mappings
     *
     * @return array<string, true> external ids which exist already, their mappings are not changed
     */
    public function insertPending(array $mappings): array
    {
        if ([] === $mappings) {
            return [];
        }
        $documents = array_map(fn (array $mapping): array => $this->createDocument($mapping['externalId'], $mapping['elementId'], self::STATE_PENDING), $mappings);
        try {
            $this->getCollection()->insertMany($documents, ['ordered' => false]);
        } catch (BulkWriteException $exception) {
            $duplicates = [];
            /** @var list<WriteError> $errors */
            $errors = $exception->getWriteResult()->getWriteErrors();
            foreach ($errors as $error) {
                if (self::DUPLICATE_KEY_ERROR !== $error->getCode()) {
                    throw $exception;
                }
                $duplicates[$mappings[$error->getIndex()]['externalId']->toString()] = true;
            }
            if ([] === $duplicates) {
                throw $exception;
            }

            return $duplicates;
        }

        return [];
    }

    /**
     * Points an existing mapping to another element which is about to be created.
     */
    public function reassign(ExternalId $externalId, Uuid $elementId): void
    {
        $this->getCollection()->updateOne(
            ['_id' => $externalId->toString()],
            ['$set' => ['elementId' => $elementId->toString(), 'state' => self::STATE_PENDING]]
        );
    }

    /**
     * Writes finished mappings, used while a backup is loaded.
     *
     * @param list<array{externalId: ExternalId, elementId: Uuid}> $mappings
     */
    public function restore(array $mappings): void
    {
        if ([] === $mappings) {
            return;
        }
        $this->getCollection()->bulkWrite(array_map(fn (array $mapping): array => [
            'replaceOne' => [
                ['_id' => $mapping['externalId']->toString()],
                $this->createDocument($mapping['externalId'], $mapping['elementId'], self::STATE_DONE),
                ['upsert' => true],
            ],
        ], $mappings));
    }

    /**
     * @param list<string> $ids
     */
    public function markDone(array $ids): void
    {
        if ([] === $ids) {
            return;
        }
        $this->getCollection()->updateMany(['_id' => ['$in' => $ids]], ['$set' => ['state' => self::STATE_DONE]]);
    }

    /**
     * Removes mappings, but only if they still point to the given element.
     *
     * @param array<string, string> $elementIds element id by external id
     */
    public function delete(array $elementIds): void
    {
        if ([] === $elementIds) {
            return;
        }
        $operations = [];
        foreach ($elementIds as $externalId => $elementId) {
            $operations[] = ['deleteOne' => [['_id' => (string) $externalId, 'elementId' => $elementId]]];
        }
        $this->getCollection()->bulkWrite($operations, ['ordered' => false]);
    }

    public function hasRecords(Uuid $collectionId): bool
    {
        $prefix = $collectionId->toString();

        // all ids which start with `<collection>-`, `.` is the character after `-`
        return null !== $this->getCollection()->findOne(
            ['_id' => ['$gte' => $prefix.'-', '$lt' => $prefix.'.']],
            ['projection' => ['_id' => 1]]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createDocument(ExternalId $externalId, Uuid $elementId, string $state): array
    {
        return [
            '_id' => $externalId->toString(),
            'elementId' => $elementId->toString(),
            'key' => $externalId->key,
            'state' => $state,
        ];
    }

    private function getCollection(): Collection
    {
        return $this->mongoEntityManager->getClient()->selectCollection((string) $this->mongoEntityManager->getDatabase(), self::COLLECTION);
    }
}
