<?php

declare(strict_types=1);

namespace App\Type;

enum RedisPrefixType: string
{
    case TOKEN = 'token:';
    case USER_ROLES = 'user-roles:';
    /** held while a request with an `Idempotency-Key` is processed, holds its fingerprint */
    case LOCK_IDEMPOTENCY = 'lock:idempotency:';
    /** `idempotency-filter:{epoch}`, Bloom filter of the keys with a stored response, see {@see \App\Service\IdempotencyResponseStore} */
    case IDEMPOTENCY_FILTER = 'idempotency-filter:';
    case VALIDATED_QUERY_CYPHER_PATH_SUBSET = 'validated-query:cypher-path-subset:';
    case GRAPH_STRUCTURE = 'graph-structure:';
    case SCHEMA_GENERATION = 'schema-generation';
    case REWRITTEN_QUERY_CYPHER_PATH_SUBSET = 'rewritten-query:cypher-path-subset:';

    case ETAG_ELEMENT = 'etag:element:';
    case ETAG_CHILDREN_COLLECTION = 'etag:children:';
    case ETAG_PARENTS_COLLECTION = 'etag:parents:';
    case ETAG_RELATED_COLLECTION = 'etag:related:';
    case ETAG_INDEX_COLLECTION = 'etag:index:';
    case ETAG_FILE = 'etag:file:';

    case LOCK_UPLOAD = 'lock:upload:';
    case LOCK_FILE_CREATION = 'lock:file-creation:';
    case FILE_REPLACEMENT = 'file-replacement:';
    case LOCK_ELEMENT_REQUEST = 'lock:element-request:';
    /** held while an element with this external id is created */
    case LOCK_EXTERNAL_ID = 'lock:external-id:';
    case LOCK_RENDITION = 'lock:rendition:';
    case RENDITION_METRICS_REQUESTS = 'rendition:metrics:requests';
    case LOCK_WEBDAV_CREATION = 'lock:webdav-creation:';
    case LOCK_WEBDAV_MOVE = 'lock:webdav-move';
    case ELEMENT_LOCK = 'lock:element:';
    case ELEMENT_LOCK_TOKEN = 'lock:element-token:';
    case ELEMENT_LOCK_INDEX = 'lock:element-index';
    case ELEMENT_LOCK_INFINITE_INDEX = 'lock:element-index-infinite';
    case LOCK_ELEMENT_LOCK_CREATION = 'lock:element-lock-creation';
    case CRON_DELETE_EXPIRED_UPLOAD = 'cron:delete-expired-upload:';
    case MPHF_VERSION = 'mphf-version';
    case MPHF_NEXT_BUILD = 'mphf-next-build';
    case MPHF_LAST_BUILD = 'mphf-last-build';
    case MPHF_OVERLAY = 'mphf-overlay:';
    case ELEMENT_ID_FILTER = 'element-id-filter:';
    case LOCK_MAINTENANCE = 'lock:maintenance:';
    case LOCK_SCHEMA = 'lock:schema:';
    case LOCK_MIGRATION = 'lock:migration:';
    case LOCK_TYPE_WRITE = 'lock:type-write:';

    /** incremented whenever a worker or its RUNS_AS relation is written, see {@see \App\Service\Worker\WorkerVersionService} */
    case WORKERS_RULES_VERSION = 'workers:rules:version';
    case LOCK_WORKER_DEFINITION = 'lock:worker-definition';
    /** `workers:pending:{workerId}:{elementId}`, the id of the job which waits for the element, see merging at enqueue */
    case WORKERS_PENDING = 'workers:pending:';
    /** `workers:job:{jobId}`, the state of a job which was handed out */
    case WORKERS_JOB = 'workers:job:';
    /** `workers:inprogress:{workerId}`, the ids of the jobs in progress, for monitoring only */
    case WORKERS_INPROGRESS = 'workers:inprogress:';
    /** `workers:locked:{workerId}`, the ids of the jobs which wait for a lock, for monitoring only */
    case WORKERS_LOCKED = 'workers:locked:';
    /** the last job which was started for a worker and an element, `<workerId>:<elementId>` */
    case WORKERS_STARTED_JOB = 'workers:started-job:';
    /** `workers:metrics:jobs:{workerId}`, hash with the number of jobs by outcome and since when they are counted */
    case WORKERS_METRICS_JOBS = 'workers:metrics:jobs:';

    /** sorted set of the ids of deleted workers, by time of deletion, see {@see \App\Service\Worker\WorkerCleanupService} */
    case WORKERS_DELETED = 'workers:deleted';

    /** set to reject all JWTs and to issue none, see {@see \App\Service\Jwt\JwtKillSwitchService} */
    case JWT_KILL_ALL = 'jwt:kill:all';
    case JWT_KILL_KID = 'jwt:kill:kid:';
}
