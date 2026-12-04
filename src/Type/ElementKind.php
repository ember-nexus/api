<?php

declare(strict_types=1);

namespace App\Type;

enum ElementKind: string
{
    case NODE = 'node';
    case RELATION = 'relation';
    /** the schema `default`, which holds the settings for all types, it is neither a label nor a relation type */
    case DEFAULT = 'default';
}
