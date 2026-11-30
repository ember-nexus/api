<?php

declare(strict_types=1);

namespace App\EventSystem\Schema\Event;

use App\Contract\EventInterface;
use App\Trait\StoppableEventTrait;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaRevisionAction;

/**
 * Dispatched after the schema of a type was written, e.g. to trigger the migration of the databases.
 */
class SchemaAfterWriteEvent implements EventInterface
{
    use StoppableEventTrait;

    /**
     * @param list<string> $changes
     */
    public function __construct(
        private ?SchemaDefinition $before,
        private SchemaDefinition $after,
        private SchemaRevisionAction $action,
        private array $changes,
    ) {
    }

    public function getBefore(): ?SchemaDefinition
    {
        return $this->before;
    }

    public function getAfter(): SchemaDefinition
    {
        return $this->after;
    }

    public function getAction(): SchemaRevisionAction
    {
        return $this->action;
    }

    /**
     * @return list<string> the changed parts of the schema, `mode`, `files` and `properties.<name>`
     */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
