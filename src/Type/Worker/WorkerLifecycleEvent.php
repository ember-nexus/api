<?php

declare(strict_types=1);

namespace App\Type\Worker;

use App\Type\Uuid;

/**
 * A lifecycle event of an element which was written (`postCreate`, `postUpdate`, `postDelete`), after the write was
 * persisted. Workers are matched against it.
 *
 * The values (`document`, `previous`, `changes`) exist only while the write request runs; what goes to the queue of the
 * deferred matching is {@see toMessage()}, which has names and a summary of the file, never values.
 */
final readonly class WorkerLifecycleEvent
{
    /**
     * @param array<string, mixed>      $document the properties after the write, without internal ones
     * @param array<string, mixed>      $previous the properties before the write, empty for created elements
     * @param array<string, mixed>      $changes  the properties which the request set, `null` for removed ones, in the structure of schema rules
     * @param array<string, mixed>|null $file     the file of the element as rules see it (`size`, `mimeType`, `extension`, `sha256`)
     */
    public function __construct(
        public string $type,
        public Uuid $elementId,
        public string $elementType,
        public array $document = [],
        public array $previous = [],
        public array $changes = [],
        public ?array $file = null,
    ) {
    }

    /**
     * @return list<string> the names of the changed properties
     */
    public function getChangeNames(): array
    {
        return array_map(strval(...), array_keys($this->changes));
    }

    /**
     * The `operation` of schema rules.
     */
    public function getOperation(): string
    {
        return match ($this->type) {
            WorkerDefinition::EVENT_POST_CREATE => 'create',
            WorkerDefinition::EVENT_POST_DELETE => 'delete',
            default => 'update',
        };
    }

    /**
     * @return array{elementId: string, elementType: string, event: string, changes: list<string>, file: array<string, mixed>|null}
     */
    public function toMessage(): array
    {
        return [
            'elementId' => $this->elementId->toString(),
            'elementType' => $this->elementType,
            'event' => $this->type,
            'changes' => $this->getChangeNames(),
            'file' => null === $this->file ? null : [
                'sha256' => $this->file['sha256'] ?? null,
                'size' => $this->file['size'] ?? null,
                'mimeType' => $this->file['mimeType'] ?? null,
            ],
        ];
    }
}
