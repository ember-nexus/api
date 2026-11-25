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
}
