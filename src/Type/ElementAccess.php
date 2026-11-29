<?php

declare(strict_types=1);

namespace App\Type;

use stdClass;

/**
 * Who is allowed to do what with one element, see {@see \App\Service\ElementAccessListService}.
 */
final readonly class ElementAccess
{
    /**
     * @param array<string, list<string>>                                         $access     by lowercase access type, always contains all access types; ids sorted ascending
     * @param array<string, array{type: string, name: ?string, anonymous?: true}> $principals exactly the ids which are listed in $access
     */
    public function __construct(
        private Uuid $elementId,
        private bool $public,
        private bool $truncated,
        private array $access,
        private array $principals,
    ) {
    }

    public function getElementId(): Uuid
    {
        return $this->elementId;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getAccess(): array
    {
        return $this->access;
    }

    /**
     * @return array<string, array{type: string, name: ?string, anonymous?: true}>
     */
    public function getPrincipals(): array
    {
        return $this->principals;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $id): array
    {
        return [
            'type' => '_ElementAccess',
            'id' => $id,
            'element' => $this->elementId->toString(),
            'public' => $this->public,
            'truncated' => $this->truncated,
            'access' => $this->access,
            'principals' => [] === $this->principals ? new stdClass() : $this->principals,
        ];
    }
}
