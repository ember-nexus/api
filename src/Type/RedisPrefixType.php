<?php

declare(strict_types=1);

namespace App\Type;

enum RedisPrefixType: string
{
    case TOKEN = 'token:';
    case USER_ROLES = 'user-roles:';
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
}
