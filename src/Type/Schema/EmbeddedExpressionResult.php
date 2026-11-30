<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * The outcome of one expression which was evaluated by the embedded Expr engine: either a value, or an error.
 */
readonly class EmbeddedExpressionResult
{
    /**
     * @param string|null $error failure message, null if the expression returned a value
     * @param string|null $kind  `compile`, `runtime`, `encode`, `timeout` or `panic`, null if the expression returned a value
     */
    public function __construct(
        private mixed $value,
        private ?string $error = null,
        private ?string $kind = null,
    ) {
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getKind(): ?string
    {
        return $this->kind;
    }

    public function isFailure(): bool
    {
        return null !== $this->error;
    }
}
