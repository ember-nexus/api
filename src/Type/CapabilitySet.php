<?php

declare(strict_types=1);

namespace App\Type;

use EmberNexusBundle\Service\EmberNexusConfiguration;

/**
 * Immutable set of capabilities. The wildcard `*` stands for all capabilities; it is the only supported wildcard.
 */
final readonly class CapabilitySet
{
    /**
     * @var list<string>
     */
    private array $capabilities;

    /**
     * @param list<string> $capabilities
     */
    public function __construct(array $capabilities = [])
    {
        $this->capabilities = array_values(array_unique($capabilities));
    }

    public static function empty(): self
    {
        return new self();
    }

    public function hasWildcard(): bool
    {
        return in_array(EmberNexusConfiguration::CAPABILITY_WILDCARD, $this->capabilities, true);
    }

    public function isEmpty(): bool
    {
        return 0 === count($this->capabilities);
    }

    public function contains(string $capability): bool
    {
        return $this->hasWildcard() || in_array($capability, $this->capabilities, true);
    }

    /**
     * @param list<string> $capabilities
     */
    public function containsAll(array $capabilities): bool
    {
        foreach ($capabilities as $capability) {
            if (!$this->contains($capability)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Capabilities which are in both sets. The wildcard of one set is replaced by the capabilities of the other set.
     *
     * @param list<string> $capabilities
     */
    public function intersect(array $capabilities): self
    {
        $other = new self($capabilities);
        if ($this->hasWildcard()) {
            return $other;
        }
        if ($other->hasWildcard()) {
            return $this;
        }

        return new self(array_values(array_filter(
            $this->capabilities,
            static fn (string $capability): bool => $other->contains($capability)
        )));
    }

    public function union(self $other): self
    {
        return new self([...$this->capabilities, ...$other->capabilities]);
    }

    /**
     * @return list<string>
     */
    public function toList(): array
    {
        return $this->capabilities;
    }
}
