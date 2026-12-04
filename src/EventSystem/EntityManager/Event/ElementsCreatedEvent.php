<?php

declare(strict_types=1);

namespace App\EventSystem\EntityManager\Event;

use App\Contract\EventInterface;
use App\Trait\StoppableEventTrait;
use App\Type\ElementKind;

/**
 * Dispatched once at the end of every flush which created elements, after the queues of the element manager are
 * empty again. Listeners may therefore write further elements.
 */
class ElementsCreatedEvent implements EventInterface
{
    use StoppableEventTrait;

    /**
     * @param array<string, ElementKind> $createdTypes the kinds of the node labels and relation types of the created elements, by type
     */
    public function __construct(
        private array $createdTypes,
    ) {
    }

    /**
     * @return array<string, ElementKind>
     */
    public function getCreatedTypes(): array
    {
        return $this->createdTypes;
    }
}
