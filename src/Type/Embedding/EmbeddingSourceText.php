<?php

declare(strict_types=1);

namespace App\Type\Embedding;

/**
 * What the source expression of an embedding returned for an element: a text, which is turned into a vector, no text
 * (`null` or an empty string, the vector is removed), or an error (anything else, including failed evaluations).
 */
final readonly class EmbeddingSourceText
{
    private function __construct(
        public ?string $text,
        public ?string $error,
    ) {
    }

    public static function text(string $text): self
    {
        return new self($text, null);
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    public static function error(string $error): self
    {
        return new self(null, $error);
    }

    public function isError(): bool
    {
        return null !== $this->error;
    }

    public function hasText(): bool
    {
        return null !== $this->text;
    }

    public function equals(self $other): bool
    {
        return $this->text === $other->text && $this->error === $other->error;
    }
}
