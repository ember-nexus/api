<?php

declare(strict_types=1);

namespace App\Type;

enum EtagType: string
{
    case ELEMENT = 'element';
    case PARENTS_COLLECTION = 'parents';
    case CHILDREN_COLLECTION = 'children';
    case INDEX_COLLECTION = 'index';
    case RELATED_COLLECTION = 'related';
    case FILE = 'file';
    /** the rendition with the route attribute `name` of the element with the route attribute `id`, its hash is the ETag */
    case RENDITION = 'rendition';
    case SCHEMA_COLLECTION = 'schema-collection';
    case SCHEMA_REVISIONS_COLLECTION = 'schema-revisions-collection';
    case MIGRATION_COLLECTION = 'migration-collection';
    /** the schema of the type in the route attribute `type` */
    case SCHEMA = 'schema';
    /** the worker with the route attribute `idOrName` */
    case WORKER = 'worker';
    /** the migration with the route attribute `id` */
    case MIGRATION = 'migration';
}
