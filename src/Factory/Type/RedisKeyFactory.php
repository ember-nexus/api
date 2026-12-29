<?php

declare(strict_types=1);

namespace App\Factory\Type;

use App\Type\MaintenanceLockType;
use App\Type\MphfOverlaySlot;
use App\Type\RedisKey;
use App\Type\RedisPrefixType;
use App\Type\Uuid;

class RedisKeyFactory
{
    // todo implement
    public function getTokenRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::TOKEN,
            ''
        );
    }

    /**
     * Caches the role assignments of a user, see {@see \App\Service\UserRoleService}.
     */
    public function getUserRolesRedisKey(Uuid $userId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::USER_ROLES,
            $userId->toString()
        );
    }

    /**
     * Holds the node labels and relation types of the database, see {@see \App\Service\GraphStructureService}.
     */
    public function getGraphStructureRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::GRAPH_STRUCTURE,
            ''
        );
    }

    /**
     * Counter which is incremented whenever a schema changes, the compiled schema cache of every instance is named by
     * it, see {@see \App\Service\Schema\SchemaCacheService}.
     */
    public function getSchemaGenerationRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::SCHEMA_GENERATION,
            ''
        );
    }

    /**
     * Serializes the creation and the changes of the schema of a type.
     */
    public function getSchemaLockRedisKey(string $typeName): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_SCHEMA,
            $typeName
        );
    }

    /**
     * Held while a migration is executed.
     */
    public function getMigrationLockRedisKey(string $migrationId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_MIGRATION,
            $migrationId
        );
    }

    /**
     * Held while the databases of a type are prepared for its schema, element writes of the type are refused meanwhile.
     */
    public function getTypeWriteLockRedisKey(string $typeName): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_TYPE_WRITE,
            $typeName
        );
    }

    /**
     * Held while a request with an `Idempotency-Key` is processed, see {@see \App\Service\IdempotencyKeyService}.
     */
    public function getIdempotencyLockRedisKey(string $hashedKey): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_IDEMPOTENCY,
            $hashedKey
        );
    }

    public function getIdempotencyFilterRedisKey(int $epoch): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::IDEMPOTENCY_FILTER,
            (string) $epoch
        );
    }

    public function getRewrittenQueryCypherPathSubsetRedisKey(string $cypherQuery): RedisKey
    {
        $hashedCypherQuery = hash('sha256', $cypherQuery);

        return new RedisKey(
            RedisPrefixType::REWRITTEN_QUERY_CYPHER_PATH_SUBSET,
            $hashedCypherQuery
        );
    }

    public function getValidatedQueryCypherPathSubsetRedisKey(string $cypherQuery): RedisKey
    {
        $hashedCypherQuery = hash('sha256', $cypherQuery);

        return new RedisKey(
            RedisPrefixType::VALIDATED_QUERY_CYPHER_PATH_SUBSET,
            $hashedCypherQuery
        );
    }

    public function getEtagElementRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_ELEMENT,
            $elementId->toString()
        );
    }

    public function getEtagChildrenCollectionRedisKey(Uuid $parentId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_CHILDREN_COLLECTION,
            $parentId->toString()
        );
    }

    public function getEtagParentsCollectionRedisKey(Uuid $childId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_PARENTS_COLLECTION,
            $childId->toString()
        );
    }

    public function getEtagRelatedCollectionRedisKey(Uuid $centerId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_RELATED_COLLECTION,
            $centerId->toString()
        );
    }

    public function getEtagIndexCollectionRedisKey(Uuid $userId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_INDEX_COLLECTION,
            $userId->toString()
        );
    }

    public function getEtagFileRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ETAG_FILE,
            $elementId->toString()
        );
    }

    public function getUploadLockRedisKey(Uuid $uploadId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_UPLOAD,
            $uploadId->toString()
        );
    }

    public function getFileCreationLockRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_FILE_CREATION,
            $elementId->toString()
        );
    }

    public function getFileReplacementRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::FILE_REPLACEMENT,
            $elementId->toString()
        );
    }

    public function getWebDavMoveLockRedisKey(): RedisKey
    {
        return new RedisKey(RedisPrefixType::LOCK_WEBDAV_MOVE, '');
    }

    public function getWebDavCreationLockRedisKey(Uuid $parentId, string $name): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_WEBDAV_CREATION,
            $parentId->toString().':'.hash('sha256', $name)
        );
    }

    /**
     * Locks which clients took on an element (WebDAV `LOCK`), one hash per element: lock token => JSON.
     */
    public function getElementLockRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ELEMENT_LOCK,
            $elementId->toString()
        );
    }

    public function getElementRequestLockRedisKey(Uuid $elementId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_ELEMENT_REQUEST,
            $elementId->toString()
        );
    }

    public function getExternalIdLockRedisKey(string $externalId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_EXTERNAL_ID,
            $externalId
        );
    }

    public function getCronDeleteExpiredUploadRedisKey(string $uploadId): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::CRON_DELETE_EXPIRED_UPLOAD,
            $uploadId
        );
    }

    /**
     * Holds the file name of the current MPHF build; absent means that no MPHF is available.
     */
    public function getMphfVersionRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::MPHF_VERSION,
            ''
        );
    }

    /**
     * Unix timestamp of the next scheduled MPHF build; the string `false` disables the scheduled builds, absent means
     * that a build is due.
     */
    public function getMphfNextBuildRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::MPHF_NEXT_BUILD,
            ''
        );
    }

    /**
     * Unix timestamp (with milliseconds) of the end of the last MPHF build.
     */
    public function getMphfLastBuildRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::MPHF_LAST_BUILD,
            ''
        );
    }

    /**
     * One of the two parent keys of the overlay, a hash which maps element ids to their types. Which one takes new
     * writes is stored in {@see getMphfOverlayActiveRedisKey()}.
     */
    public function getMphfOverlayRedisKey(MphfOverlaySlot $slot): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::MPHF_OVERLAY,
            $slot->value
        );
    }

    /**
     * One of the two Bloom filters of element ids, see {@see \App\Service\Mphf\ElementIdFilterService}.
     */
    public function getElementIdFilterRedisKey(MphfOverlaySlot $slot): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ELEMENT_ID_FILTER,
            $slot->value
        );
    }

    /**
     * Names the slot of the element id filter which takes new ids.
     */
    public function getElementIdFilterActiveRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ELEMENT_ID_FILTER,
            'active'
        );
    }

    /**
     * Names the slot of the element id filter which is complete, i.e. contains every element which exists. Absent
     * while the filter is built, or if it was never built.
     */
    public function getElementIdFilterReadyRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::ELEMENT_ID_FILTER,
            'ready'
        );
    }

    public function getMphfOverlayActiveRedisKey(): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::MPHF_OVERLAY,
            'active'
        );
    }

    public function getMaintenanceLockRedisKey(MaintenanceLockType $type): RedisKey
    {
        return new RedisKey(
            RedisPrefixType::LOCK_MAINTENANCE,
            $type->value
        );
    }

    /**
     * The ids of the elements which have locks, or had them lately.
     */
    public function getElementLockIndexRedisKey(bool $onlyInfinite): RedisKey
    {
        return new RedisKey($onlyInfinite ? RedisPrefixType::ELEMENT_LOCK_INFINITE_INDEX : RedisPrefixType::ELEMENT_LOCK_INDEX, '');
    }

    /**
     * Holds the id of the element which was locked with the token.
     */
    public function getElementLockTokenRedisKey(string $token): RedisKey
    {
        return new RedisKey(RedisPrefixType::ELEMENT_LOCK_TOKEN, $token);
    }

    public function getElementLockCreationRedisKey(): RedisKey
    {
        return new RedisKey(RedisPrefixType::LOCK_ELEMENT_LOCK_CREATION, '');
    }
}
