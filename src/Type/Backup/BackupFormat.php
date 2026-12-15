<?php

declare(strict_types=1);

namespace App\Type\Backup;

/**
 * How the nodes and relations of a backup are stored. `backup:load` reads both, also mixed within one backup.
 */
enum BackupFormat: string
{
    /** `<node|relation>/<type>/00000.ndjson`, one element per line. */
    case NDJSON = 'ndjson';
    /** `<node|relation>/<nested folders>/<id>.json`, one element per file. */
    case JSON = 'json';
}
