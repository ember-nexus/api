<?php

declare(strict_types=1);

namespace App\EventSystem\Schema\Event;

use App\Contract\EventInterface;
use App\Trait\StoppableEventTrait;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaRevisionAction;

/**
 * Dispatched while the schema of a type is written, before anything is stored. Listeners may throw an exception to
 * reject the change, e.g. to enforce naming conventions or to protect specific types.
 */
class SchemaBeforeWriteEvent implements EventInterface
{
    use StoppableEventTrait;

    public function __construct(
        private ?SchemaDefinition $before,
        private SchemaDefinition $after,
        private SchemaRevisionAction $action,
    ) {
    }

    /**
     * @return SchemaDefinition|null null if the schema did not exist before
     */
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
}
