<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\Event;

use App\Contract\EventInterface;
use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Trait\StoppableEventTrait;

class ElementPostDeleteEvent implements EventInterface
{
    use StoppableEventTrait;

    public function __construct(
        private NodeElementInterface|RelationElementInterface $element,
        private bool $batched = false,
    ) {
    }

    /**
     * Whether the element is part of a bulk write, whose ETags and search access are handled for all elements at once
     * by the writer instead of by the listeners of this event.
     */
    public function isBatched(): bool
    {
        return $this->batched;
    }

    public function getElement(): RelationElementInterface|NodeElementInterface
    {
        return $this->element;
    }

    public function setElement(RelationElementInterface|NodeElementInterface $element): void
    {
        $this->element = $element;
    }
}
