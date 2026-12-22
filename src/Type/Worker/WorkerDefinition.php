<?php

declare(strict_types=1);

namespace App\Type\Worker;

use App\Type\Uuid;

/**
 * The definition of a worker, see the element type `Worker`.
 */
final readonly class WorkerDefinition
{
    public const string EVENT_POST_CREATE = 'postCreate';
    public const string EVENT_POST_UPDATE = 'postUpdate';
    public const string EVENT_POST_DELETE = 'postDelete';
    public const array EVENTS = [self::EVENT_POST_CREATE, self::EVENT_POST_UPDATE, self::EVENT_POST_DELETE];

    /**
     * @param list<string> $events
     * @param list<string> $types  type patterns, see {@see \App\Service\Worker\WorkerTypePatternService}
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public ?string $description,
        public bool $enabled,
        public int $priority,
        public ?string $exclusiveKey,
        public array $events,
        public array $types,
        public ?string $rule,
        public ?Uuid $userId = null,
        public bool $ruleUsesPrevious = false,
    ) {
    }

    /**
     * A worker without a `RUNS_AS` relation is disabled.
     */
    public function isActive(): bool
    {
        return $this->enabled && null !== $this->userId;
    }

    /**
     * @return array<string, mixed> the representation of the endpoints
     */
    public function toResponseArray(): array
    {
        return [
            'type' => '_Worker',
            'id' => $this->id->toString(),
            'name' => $this->name,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'priority' => $this->priority,
            'exclusiveKey' => $this->exclusiveKey,
            'events' => $this->events,
            'types' => $this->types,
            'rule' => $this->rule,
            'user' => $this->userId?->toString(),
        ];
    }
}
