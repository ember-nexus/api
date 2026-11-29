<?php

declare(strict_types=1);

namespace App\Type;

enum AccessType: string
{
    case READ = 'READ';
    case CREATE = 'CREATE';
    case UPDATE = 'UPDATE';
    case DELETE = 'DELETE';
    case SEARCH = 'SEARCH';
    /**
     * Allows to hand out, change and revoke access granting relations (`OWNS`, `IS_IN_GROUP`, `HAS_X_ACCESS`) which
     * point to the element. The relation type is `HAS_GOVERN_ACCESS`.
     */
    case GOVERN = 'GOVERN';
    /**
     * Allows to run executable elements, i.e. nodes of the type `SavedSearch` (later also actions), through their
     * execution endpoints, e.g. `POST /search/<uuid>`. It is independent of read access: neither implies the other.
     * It has no effect on other elements, is only checked by execution endpoints and is not indexed in Elasticsearch.
     * The relation type is `HAS_EXECUTE_ACCESS`; `OWNS` includes it.
     */
    case EXECUTE = 'EXECUTE';
}
