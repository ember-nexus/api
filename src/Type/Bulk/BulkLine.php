<?php

declare(strict_types=1);

namespace App\Type\Bulk;

use App\Type\Uuid;

/**
 * One line of a bulk request and, once it is processed, its result. The data of the line is not kept: it is read from
 * the body again when it is needed, so that big requests are not held in memory twice.
 */
class BulkLine
{
    public ?BulkMethod $method = null;
    /**
     * Id of the element which the line targets; of a new node or relation it is generated if the client sends none.
     */
    public ?Uuid $id = null;
    public ?string $type = null;
    public ?Uuid $startId = null;
    public ?Uuid $endId = null;

    private ?int $status = null;
    private ?string $location = null;
    /**
     * @var array<string, mixed>|null
     */
    private ?array $problem = null;

    public function __construct(
        public readonly int $number,
        public readonly int $offset,
        public readonly int $length,
    ) {
    }

    public function isRelationCreation(): bool
    {
        return BulkMethod::POST === $this->method && (null !== $this->startId || null !== $this->endId);
    }

    public function isDone(): bool
    {
        return null !== $this->status;
    }

    public function isFailed(): bool
    {
        return null !== $this->problem;
    }

    public function succeed(int $status, ?string $location = null): void
    {
        $this->status = $status;
        $this->location = $location;
        $this->problem = null;
    }

    /**
     * @param array<string, mixed> $problem
     */
    public function fail(int $status, array $problem): void
    {
        $this->status = $status;
        $this->location = null;
        $this->problem = $problem;
    }

    /**
     * @return array<string, mixed>
     */
    public function toResult(): array
    {
        $result = ['line' => $this->number, 'status' => $this->status];
        if (null !== $this->location) {
            $result['location'] = $this->location;
        }
        if (null !== $this->problem) {
            $result['problem'] = $this->problem;
        }

        return $result;
    }
}
