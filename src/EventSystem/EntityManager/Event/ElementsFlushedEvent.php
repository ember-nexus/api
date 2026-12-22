<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\Event;

use App\Contract\EventInterface;
use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Trait\StoppableEventTrait;

/**
 * Dispatched at the end of every flush which wrote elements, when everything is persisted in all databases. Lifecycle
 * events of workers are emitted from it. The queues of the element manager are empty again.
 */
class ElementsFlushedEvent implements EventInterface
{
    use StoppableEventTrait;

    /**
     * @param list<NodeElementInterface|RelationElementInterface> $created
     * @param list<NodeElementInterface|RelationElementInterface> $merged
     * @param list<NodeElementInterface|RelationElementInterface> $deleted
     * @param array<string, true>                                 $filesChanged the ids of the merged elements whose file differs from the stored one
     */
    public function __construct(
        private array $created,
        private array $merged,
        private array $deleted,
        private array $filesChanged,
    ) {
    }

    /**
     * @return list<NodeElementInterface|RelationElementInterface>
     */
    public function getCreated(): array
    {
        return $this->created;
    }

    /**
     * @return list<NodeElementInterface|RelationElementInterface>
     */
    public function getMerged(): array
    {
        return $this->merged;
    }

    /**
     * @return list<NodeElementInterface|RelationElementInterface>
     */
    public function getDeleted(): array
    {
        return $this->deleted;
    }

    public function hasFileChanged(NodeElementInterface|RelationElementInterface $element): bool
    {
        $id = $element->getId();

        return null !== $id && array_key_exists($id->toString(), $this->filesChanged);
    }
}
