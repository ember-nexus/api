<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\Event;

use App\Contract\ElementInterface;
use App\Contract\EventInterface;
use App\Trait\StoppableEventTrait;
use App\Type\Uuid;

class ElementPropertyChangeEvent implements EventInterface
{
    use StoppableEventTrait;

    /**
     * @param array<string, mixed>      $changedProperties
     * @param array<string, mixed>|null $previousProperties the stored properties before the request, if they differ from
     *                                                      the ones of the element, e.g. because PUT reset them already
     * @param Uuid|null                 $elementId          the id of a created element, which does not exist as object yet
     */
    public function __construct(
        private string $labelOrType,
        private ?ElementInterface $element,
        private array $changedProperties,
        private ?array $previousProperties = null,
        private ?Uuid $elementId = null,
    ) {
    }

    /**
     * The id of the written element, also for elements which are created.
     */
    public function getElementId(): ?Uuid
    {
        return $this->elementId ?? $this->element?->getId();
    }

    /**
     * @param array<string, mixed> $changedProperties
     */
    public function setChangedProperties(array $changedProperties): static
    {
        $this->changedProperties = $changedProperties;

        return $this;
    }

    public function getLabelOrType(): string
    {
        return $this->labelOrType;
    }

    public function getElement(): ?ElementInterface
    {
        return $this->element;
    }

    /**
     * The stored properties before the request, null if the element is created.
     *
     * @return array<string, mixed>|null
     */
    public function getPreviousProperties(): ?array
    {
        return $this->previousProperties ?? $this->element?->getProperties();
    }

    /**
     * @return array<string, mixed>
     */
    public function getChangedProperties(): array
    {
        return $this->changedProperties;
    }
}
