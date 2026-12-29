<?php

declare(strict_types=1);

namespace App\Type\Bulk;

enum BulkMethod: string
{
    case POST = 'POST';
    case PUT = 'PUT';
    case PATCH = 'PATCH';
    case DELETE = 'DELETE';
}
