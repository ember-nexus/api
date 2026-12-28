<?php

declare(strict_types=1);

namespace App\Type\Worker;

use App\Type\Uuid;

/**
 * The identity of a request which was authenticated with the JWT of a job: the job, the worker user which acts and the
 * elements which the job can access beyond the access of the user.
 */
final readonly class JobScope
{
    /**
     * @param list<string> $elementIds
     * @param list<string> $kids       the keys which signed the token of the request and its predecessors
     */
    public function __construct(
        public string $jobId,
        public string $workerId,
        public int $attempt,
        public Uuid $userId,
        public array $elementIds,
        public array $kids = [],
    ) {
    }

    public function contains(Uuid $elementId): bool
    {
        return in_array($elementId->toString(), $this->elementIds, true);
    }
}
