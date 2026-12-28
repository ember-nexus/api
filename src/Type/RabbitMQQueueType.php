<?php

declare(strict_types=1);

namespace App\Type;

enum RabbitMQQueueType: string
{
    case ELASTICSEARCH_UPDATE_OWNERSHIP_QUEUE = 'ELASTICSEARCH_UPDATE_OWNERSHIP';
    case ELASTICSEARCH_REINDEX_FILE_QUEUE = 'ELASTICSEARCH_REINDEX_FILE';
    case UPLOAD_FINALIZATION_QUEUE = 'UPLOAD_FINALIZATION';
    case MIGRATION_QUEUE = 'MIGRATION';
    case EMBEDDING_QUEUE = 'EMBEDDING';
    case RECURSIVE_DELETION_QUEUE = 'RECURSIVE_DELETION';
    case WEBDAV_COPY_QUEUE = 'WEBDAV_COPY';
    /** events which are matched against the workers in the background, see {@see \App\Service\Worker\WorkerMatchingService} */
    case WORKER_MATCHING_QUEUE = 'ember-nexus.worker-matching';
}
