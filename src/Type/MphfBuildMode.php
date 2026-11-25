<?php

declare(strict_types=1);

namespace App\Type;

/**
 * Why an MPHF build is requested, see {@see \App\Service\Mphf\MphfBuildService::build()}.
 */
enum MphfBuildMode: string
{
    /** The build is required, e.g. after a backup load: it waits out the minimum time since the last build. */
    case ALWAYS = 'always';
    /** A person asked for it (`--force`): skipped if the last build is too recent, otherwise built. */
    case FORCED = 'forced';
    /** The cron job: built only if the overlay is big, or the next build time has come. */
    case SCHEDULED = 'scheduled';
}
