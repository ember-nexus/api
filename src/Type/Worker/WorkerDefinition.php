<?php

declare(strict_types=1);

namespace App\Type\Worker;

use App\Type\Uuid;

/**
 * The definition of a worker, see the element type `Worker`.
 */
final readonly class WorkerDefinition
{
    public const string EVENT_CREATE = 'create';
    public const string EVENT_UPDATE = 'update';
    public const string EVENT_DELETE = 'delete';
    public const array EVENTS = [self::EVENT_CREATE, self::EVENT_UPDATE, self::EVENT_DELETE];

    /**
     * @param list<string>         $events
     * @param list<string>         $types      type patterns, see {@see \App\Service\Worker\WorkerTypePatternService}
     * @param array<string, mixed> $serverData the properties which the API sets on every element, e.g. `createdAt`
     * @param list<string>         $renditions names of the renditions which the worker produces on request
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
        public array $serverData = [],
        public array $renditions = [],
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
     * @return array<string, mixed> the representation of the endpoints, in the shape of elements
     */
    public function toResponseArray(): array
    {
        return [
            'type' => 'Worker',
            'id' => $this->id->toString(),
            'data' => [...$this->toDefinitionArray(), ...$this->serverData],
        ];
    }

    /**
     * @return array<string, mixed> the properties which `PUT` and `PATCH` write
     */
    public function toDefinitionArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'priority' => $this->priority,
            'exclusiveKey' => $this->exclusiveKey,
            'events' => $this->events,
            'types' => $this->types,
            'rule' => $this->rule,
            'renditions' => $this->renditions,
            'user' => $this->userId?->toString(),
        ];
    }
}
