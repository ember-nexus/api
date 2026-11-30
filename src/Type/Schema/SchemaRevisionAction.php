<?php

declare(strict_types=1);

namespace App\Type\Schema;

enum SchemaRevisionAction: string
{
    case UPDATE = 'update';
    case RESET = 'reset';
    case SYNC = 'sync';
}
