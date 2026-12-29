<?php

declare(strict_types=1);

namespace App\Type\Bulk;

use App\Type\Uuid;

/**
 * State of one bulk request.
 */
class BulkRequest
{
    /**
     * @var array<string, true> ids of new nodes which could not be created
     */
    public array $failedNodeIds = [];
    /**
     * @var array<string, true> ids of the elements which the request deletes
     */
    public array $deletedIds = [];
    /**
     * @var array<string, string> request lock token by element id
     */
    public array $requestLocks = [];

    /**
     * @param Uuid|null $parentId owner of new nodes for `POST /<id>`, null for `POST /`
     */
    public function __construct(
        public readonly string $body,
        public readonly Uuid $userId,
        public readonly ?Uuid $parentId,
        public readonly bool $rejectOrphans,
    ) {
    }
}
